import { beforeAll, describe, expect, test } from 'bun:test';
import { existsSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fakeOtlpServer, fakeOtlpUnixServer, otlpSpans } from './helpers.js';

const root = join(import.meta.dir, '..');
const dist = join(root, 'dist');

beforeAll(() => {
  if (!existsSync(join(dist, 'register.js'))) {
    const build = Bun.spawnSync(['bun', 'run', 'build'], { cwd: root });
    if (build.exitCode !== 0) throw new Error(build.stderr.toString());
  }
});

describe('Node.js Unix socket transport', () => {
  test('traces, logs and metrics go to FOREST_APM_OTLP_SOCKET', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'forest-apm-uds-'));
    const socketPath = join(dir, 'otlp.sock');
    const agent = await fakeOtlpUnixServer(socketPath);

    try {
      const proc = Bun.spawn(['node', '--import', join(dist, 'register.js'), join(import.meta.dir, 'fixtures/uds-app.mjs')], {
        cwd: root,
        env: {
          ...process.env,
          FOREST_APM_OTLP_SOCKET: socketPath,
          FOREST_APM_OTLP_ENDPOINT: '',
          OTEL_EXPORTER_OTLP_ENDPOINT: '',
          FOREST_APM_SERVICE_NAME: 'uds-app',
          FOREST_SITE_ID: '01JUDS',
          FOREST_APM_TEST_DIST_INDEX: join(dist, 'index.js'),
        },
        stdout: 'pipe',
        stderr: 'pipe',
      });

      const [code, out, err] = await Promise.all([proc.exited, new Response(proc.stdout).text(), new Response(proc.stderr).text()]);
      expect({ code, err }).toEqual({ code: 0, err: '' });
      expect(out).toBe('');

      await agent.waitFor(
        (r) => ['/v1/traces', '/v1/logs', '/v1/metrics'].every((path) => r.some((entry) => entry.path === path)),
        10_000,
      );

      expect([...new Set(agent.received.map((r) => r.path))].sort()).toEqual(['/v1/logs', '/v1/metrics', '/v1/traces']);

      const spans = otlpSpans(agent.received);
      const span = spans.find((s) => s.name === 'uds.span');
      expect(span).toBeDefined();
      expect(span!.resource).toMatchObject({ 'service.name': 'uds-app', 'forest.site.id': '01JUDS' });

      const log = agent.received.find((r) => r.path === '/v1/logs')!;
      expect(log.body.resourceLogs[0].scopeLogs[0].logRecords[0].body.stringValue).toBe('uds log');

      const metric = agent.received.find((r) => r.path === '/v1/metrics')!;
      expect(JSON.stringify(metric.body)).toContain('uds.counter');
    } finally {
      await agent.close();
      rmSync(dir, { recursive: true, force: true });
    }
  }, 30_000);

  test('an explicit HTTP endpoint takes precedence over a present socket', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'forest-apm-uds-'));
    const socketPath = join(dir, 'otlp.sock');
    const unixAgent = await fakeOtlpUnixServer(socketPath);
    const httpAgent = await fakeOtlpServer();

    try {
      const proc = Bun.spawn(['node', '--import', join(dist, 'register.js'), join(import.meta.dir, 'fixtures/uds-app.mjs')], {
        cwd: root,
        env: {
          ...process.env,
          FOREST_APM_OTLP_SOCKET: socketPath,
          FOREST_APM_OTLP_ENDPOINT: httpAgent.url,
          OTEL_EXPORTER_OTLP_ENDPOINT: '',
          FOREST_APM_SERVICE_NAME: 'http-wins',
          FOREST_APM_TEST_DIST_INDEX: join(dist, 'index.js'),
        },
        stdout: 'pipe',
        stderr: 'pipe',
      });

      const [code, , err] = await Promise.all([proc.exited, new Response(proc.stdout).text(), new Response(proc.stderr).text()]);
      expect({ code, err }).toEqual({ code: 0, err: '' });

      await httpAgent.waitFor((r) => r.some((entry) => entry.path === '/v1/traces'), 10_000);
      expect(otlpSpans(httpAgent.received).some((s) => s.name === 'uds.span')).toBe(true);
      expect(unixAgent.received).toEqual([]);
    } finally {
      await unixAgent.close();
      await httpAgent.close();
      rmSync(dir, { recursive: true, force: true });
    }
  }, 30_000);
});

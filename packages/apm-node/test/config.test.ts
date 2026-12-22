import { readFileSync } from 'node:fs';
import { describe, expect, test } from 'bun:test';
import { DEFAULT_ENDPOINT, DEFAULT_SOCKET, resolveOptions } from '../src/config.js';
import { VERSION as EXPORTED_VERSION } from '../src/index.js';
import { forestResourceAttributes } from '../src/resource.js';
import { VERSION } from '../src/version.js';

describe('endpoint / socket resolution', () => {
  test('an explicit HTTP endpoint wins over a socket', () => {
    const options = resolveOptions({ endpoint: 'http://example.test:4318/', socket: '/tmp/forest.sock' });
    expect(options.endpoint).toBe('http://example.test:4318');
    expect(options.socket).toBe('/tmp/forest.sock');
    expect(options.transport).toBe('http');
  });

  test('socket paths accept the unix: prefix', () => {
    const options = resolveOptions({ socket: 'unix:///tmp/forest.sock' });
    expect(options.socket).toBe('/tmp/forest.sock');
  });

  test('falls back to the HTTP endpoint when the socket is absent', () => {
    const options = resolveOptions({ socket: '/nonexistent/forest-apm.sock' });
    expect(options.socket).toBe('/nonexistent/forest-apm.sock');
    expect(options.endpoint).toBe(DEFAULT_ENDPOINT);
    expect(options.transport).toBe('http');
  });

  test('the default socket path is documented and exported', () => {
    expect(DEFAULT_SOCKET).toBe('/run/forest/otlp.sock');
  });
});

describe('package version parity', () => {
  test('VERSION and resource attributes match package.json version', () => {
    const pkg = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8')) as { version: string };
    expect(VERSION).toBe(pkg.version);
    expect(EXPORTED_VERSION).toBe(pkg.version);
    expect(forestResourceAttributes({ serviceName: 'test', resourceAttributes: {} })['telemetry.sdk.version']).toBe(pkg.version);
  });
});

import { describe, expect, test } from 'bun:test';
import { DEFAULT_ENDPOINT, DEFAULT_SOCKET, resolveOptions } from '../src/config.js';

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

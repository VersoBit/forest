import type { Attributes } from '@opentelemetry/api';
import { statSync } from 'node:fs';
import { env, runtime } from './env.js';

export const DEFAULT_ENDPOINT = 'http://127.0.0.1:4318';
export const DEFAULT_SOCKET = '/run/forest/otlp.sock';
export const DEFAULT_REDACT_KEYS = ['password', 'token', 'secret', 'authorization', 'cookie', 'api_key'];

export type Transport = 'http' | 'unix';

export type RedactCallback = (attributes: Attributes, eventType: string | undefined) => Attributes | void;

export interface ForestOptions {
  /** Disable everything (env: FOREST_APM_ENABLED=false). */
  enabled?: boolean;
  /** OTLP/HTTP base URL (env: FOREST_APM_OTLP_ENDPOINT, OTEL_EXPORTER_OTLP_ENDPOINT). Takes precedence over the socket. */
  endpoint?: string;
  /** Agent Unix socket path (env: FOREST_APM_OTLP_SOCKET). Default /run/forest/otlp.sock on Node. */
  socket?: string;
  /** service.name (env: FOREST_APM_SERVICE_NAME, OTEL_SERVICE_NAME). The agent overrides it with the site slug. */
  serviceName?: string;
  /** Root trace sample ratio 0..1, parent-based (env: FOREST_APM_SAMPLE_RATE). Default 1. */
  sampleRate?: number;
  /** Extra resource attributes. */
  resourceAttributes?: Attributes;
  /** Case-insensitive substrings; matching attribute keys / query params are redacted. */
  redactKeys?: string[];
  /** Replace quoted string literals in SQL with `?`. Default true. */
  redactQueryLiterals?: boolean;
  /** Custom redaction, runs after the built-in rules, before export. */
  redact?: RedactCallback;
  /** Enable Node auto-instrumentation (http, undici/fetch, pg, mysql2, ioredis, express, fastify). Default: true on Node. */
  autoInstrument?: boolean;
  /** Export OTLP logs from @opentelemetry/api and @opentelemetry/api-logs bridges. Default true. */
  logs?: boolean;
  /** Export OTLP metrics (http server/client duration histograms etc.). Default true on Node. */
  metrics?: boolean;
  /** Record uncaught exceptions / unhandled rejections with forest.exception.handled=false. Default true. */
  captureProcessErrors?: boolean;
  /** Request headers copied to span attributes (redacted by denylist). Default ['user-agent']. */
  captureRequestHeaders?: string[];
}

export interface ResolvedOptions {
  enabled: boolean;
  endpoint: string;
  socket: string;
  transport: Transport;
  serviceName: string | undefined;
  sampleRate: number;
  resourceAttributes: Attributes;
  redactKeys: string[];
  redactQueryLiterals: boolean;
  redact: RedactCallback | undefined;
  autoInstrument: boolean;
  logs: boolean;
  metrics: boolean;
  captureProcessErrors: boolean;
  captureRequestHeaders: string[];
}

function bool(value: string | undefined): boolean | undefined {
  if (value === undefined || value === '') return undefined;
  return !['0', 'false', 'no', 'off'].includes(value.toLowerCase());
}

function ratio(value: string | number | undefined): number | undefined {
  if (value === undefined || value === '') return undefined;
  const n = typeof value === 'number' ? value : Number(value);
  return Number.isFinite(n) ? Math.min(1, Math.max(0, n)) : undefined;
}

function nonEmpty(value: string | undefined): string | undefined {
  return value === undefined || value === '' ? undefined : value;
}

function socketPath(value: string): string {
  return value.startsWith('unix:') ? value.slice('unix:'.length).replace(/^\/\//, '') : value;
}

function socketAvailable(path: string): boolean {
  try {
    return statSync(path).isSocket();
  } catch {
    return false;
  }
}

export function resolveOptions(options: ForestOptions = {}): ResolvedOptions {
  const e = env();
  const explicitEndpoint = nonEmpty(options.endpoint) ?? nonEmpty(e.FOREST_APM_OTLP_ENDPOINT) ?? nonEmpty(e.OTEL_EXPORTER_OTLP_ENDPOINT);
  const socket = socketPath(nonEmpty(options.socket) ?? nonEmpty(e.FOREST_APM_OTLP_SOCKET) ?? DEFAULT_SOCKET);
  const transport: Transport = explicitEndpoint === undefined && runtime() === 'node' && socketAvailable(socket) ? 'unix' : 'http';

  return {
    enabled: options.enabled ?? bool(e.FOREST_APM_ENABLED) ?? true,
    endpoint: (explicitEndpoint ?? DEFAULT_ENDPOINT).replace(/\/+$/, ''),
    socket,
    transport,
    serviceName: options.serviceName ?? e.FOREST_APM_SERVICE_NAME ?? e.OTEL_SERVICE_NAME ?? e.npm_package_name,
    sampleRate: ratio(options.sampleRate) ?? ratio(e.FOREST_APM_SAMPLE_RATE) ?? 1,
    resourceAttributes: options.resourceAttributes ?? {},
    redactKeys: (options.redactKeys ?? DEFAULT_REDACT_KEYS).map((k) => k.toLowerCase()),
    redactQueryLiterals: options.redactQueryLiterals ?? true,
    redact: options.redact,
    autoInstrument: options.autoInstrument ?? bool(e.FOREST_APM_AUTO_INSTRUMENT) ?? true,
    logs: options.logs ?? bool(e.FOREST_APM_LOGS) ?? true,
    metrics: options.metrics ?? bool(e.FOREST_APM_METRICS) ?? true,
    captureProcessErrors: options.captureProcessErrors ?? true,
    captureRequestHeaders: (options.captureRequestHeaders ?? ['user-agent']).map((h) => h.toLowerCase()),
  };
}

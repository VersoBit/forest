import { context, logs, propagation, trace, type Context } from '@opentelemetry/api';
import { logs as legacyLogs } from '@opentelemetry/api-logs';
import { AsyncLocalStorageContextManager } from '@opentelemetry/context-async-hooks';
import { CompositePropagator, W3CBaggagePropagator, W3CTraceContextPropagator } from '@opentelemetry/core';
import { OTLPLogExporter } from '@opentelemetry/exporter-logs-otlp-http';
import { OTLPMetricExporter } from '@opentelemetry/exporter-metrics-otlp-http';
import { OTLPTraceExporter } from '@opentelemetry/exporter-trace-otlp-http';
import { resourceFromAttributes } from '@opentelemetry/resources';
import { BatchLogRecordProcessor, LoggerProvider, type LogRecordProcessor, type ReadWriteLogRecord } from '@opentelemetry/sdk-logs';
import { PeriodicExportingMetricReader } from '@opentelemetry/sdk-metrics';
import { NodeSDK } from '@opentelemetry/sdk-node';
import {
  BatchSpanProcessor,
  ParentBasedSampler,
  TraceIdRatioBasedSampler,
  TracerProvider,
  type SpanExporter,
  type SpanProcessor,
} from '@opentelemetry/sdk-trace';
import { resolveOptions, type ForestOptions, type ResolvedOptions } from './config.js';
import { runtime } from './env.js';
import { installProcessHandlers } from './exceptions.js';
import { nodeInstrumentations } from './instrumentations.js';
import { ForestSpanProcessor } from './mapping.js';
import { REDACTED, Redactor } from './redact.js';
import { forestResourceAttributes } from './resource.js';
import { UNIX_EXPORT_ENDPOINT, unixSocketAgentFactory } from './transport.js';

export interface ForestHandle {
  readonly options: ResolvedOptions;
  /** Export everything buffered. Bounded in time; never rejects. */
  forceFlush(): Promise<void>;
  /** Flush and stop. Bounded in time; never rejects. */
  shutdown(): Promise<void>;
}

export interface StartOverrides {
  /** Replace the OTLP span exporter (tests, custom transports). */
  spanExporter?: SpanExporter;
  /** Use a custom span processor instead of BatchSpanProcessor around the exporter. */
  spanProcessorFactory?: (exporter: SpanExporter) => SpanProcessor;
  /** Force the lightweight (non-NodeSDK) provider, as used on Bun and Deno. */
  mode?: 'node' | 'basic';
}

let active: ForestHandle | undefined;

/** Per-export budget; the agent is local, so anything slower means it is down. */
const EXPORT_TIMEOUT_MS = 2_000;

/** Resolve after `ms` at the latest; never rejects. */
function bounded(promise: Promise<unknown>, ms: number): Promise<void> {
  let timer: ReturnType<typeof setTimeout> | undefined;
  return Promise.race([
    promise.then(
      () => {},
      () => {},
    ),
    new Promise<void>((resolve) => {
      timer = setTimeout(resolve, ms);
      (timer as { unref?: () => void }).unref?.();
    }),
  ]).finally(() => clearTimeout(timer));
}

/** Redacts log attributes by the same denylist as spans. */
class ForestLogProcessor implements LogRecordProcessor {
  constructor(
    private readonly delegate: LogRecordProcessor,
    private readonly redactor: Redactor,
  ) {}

  onEmit(record: ReadWriteLogRecord, ctx?: Context): void {
    try {
      for (const key of Object.keys(record.attributes)) {
        if (this.redactor.isSensitive(key)) record.setAttribute(key, REDACTED);
      }
    } catch {
      // never throw into the app
    }
    this.delegate.onEmit(record, ctx);
  }

  forceFlush(): Promise<void> {
    return this.delegate.forceFlush();
  }

  shutdown(): Promise<void> {
    return this.delegate.shutdown();
  }
}

const noop: ForestHandle = {
  options: resolveOptions({ enabled: false }),
  forceFlush: async () => {},
  shutdown: async () => {},
};

/**
 * Start Forest APM. Idempotent: a second call returns the running handle.
 *
 * Node: NodeSDK + auto-instrumentations. Bun / Deno: a TracerProvider with the same
 * exporters and processors (instrument handlers with `withForestRequest`).
 */
export function start(options: ForestOptions = {}, overrides: StartOverrides = {}): ForestHandle {
  if (active) return active;

  const opts = resolveOptions(options);
  if (!opts.enabled) return noop;

  const redactor = new Redactor(opts.redactKeys, opts.redactQueryLiterals);
  const resource = resourceFromAttributes(forestResourceAttributes(opts));
  const sampler = new ParentBasedSampler({ root: new TraceIdRatioBasedSampler(opts.sampleRate) });
  const exportEndpoint = opts.transport === 'unix' ? UNIX_EXPORT_ENDPOINT : opts.endpoint;
  const transportOptions = opts.transport === 'unix' ? { httpAgentOptions: unixSocketAgentFactory(opts.socket) } : {};
  const exporter = overrides.spanExporter ?? new OTLPTraceExporter({ url: `${exportEndpoint}/v1/traces`, timeoutMillis: EXPORT_TIMEOUT_MS, ...transportOptions });
  const inner = overrides.spanProcessorFactory?.(exporter) ?? new BatchSpanProcessor({ exporter });
  const spanProcessor = new ForestSpanProcessor(inner, redactor, opts.redact);
  const logProcessor = opts.logs
    ? new ForestLogProcessor(new BatchLogRecordProcessor({ exporter: new OTLPLogExporter({ url: `${exportEndpoint}/v1/logs`, timeoutMillis: EXPORT_TIMEOUT_MS, ...transportOptions }) }), redactor)
    : undefined;

  const mode = overrides.mode ?? (runtime() === 'node' ? 'node' : 'basic');
  const previousLoggerProvider = logs.getLoggerProvider();
  let uninstall = () => {};
  let flush: () => Promise<void>;
  let stop: () => Promise<void>;

  if (mode === 'node') {
    // Prefer stable HTTP/DB semantic conventions from the instrumentations.
    const penv = (globalThis as { process?: { env: Record<string, string | undefined> } }).process?.env;
    if (penv && penv.OTEL_SEMCONV_STABILITY_OPT_IN === undefined) penv.OTEL_SEMCONV_STABILITY_OPT_IN = 'http,database';

    const sdk = new NodeSDK({
      resource,
      autoDetectResources: false,
      sampler,
      spanProcessors: [spanProcessor],
      logRecordProcessors: logProcessor ? [logProcessor] : [],
      // Omitting metricReaders lets NodeSDK create a default exporter even when metrics are disabled.
      metricReaders: opts.metrics
        ? [
            new PeriodicExportingMetricReader({
              exporter: new OTLPMetricExporter({ url: `${exportEndpoint}/v1/metrics`, timeoutMillis: EXPORT_TIMEOUT_MS, ...transportOptions }),
              exportIntervalMillis: 60_000,
            }),
          ]
        : [],
      instrumentations: opts.autoInstrument ? nodeInstrumentations(opts) : [],
    });
    sdk.start();

    flush = async () => {
      await spanProcessor.forceFlush();
      await logProcessor?.forceFlush();
    };
    stop = () => sdk.shutdown();
  } else {
    const provider = new TracerProvider({ resource, sampler, spanProcessors: [spanProcessor] });
    context.setGlobalContextManager(new AsyncLocalStorageContextManager().enable());
    propagation.setGlobalPropagator(
      new CompositePropagator({ propagators: [new W3CTraceContextPropagator(), new W3CBaggagePropagator()] }),
    );
    trace.setGlobalTracerProvider(provider);

    let loggerProvider: LoggerProvider | undefined;
    if (logProcessor) {
      loggerProvider = new LoggerProvider({ resource, processors: [logProcessor] });
      logs.setGlobalLoggerProvider(loggerProvider);
    }

    flush = async () => {
      await provider.forceFlush();
      await loggerProvider?.forceFlush();
    };
    stop = async () => {
      await provider.shutdown();
      await loggerProvider?.shutdown();
      trace.disable();
      context.disable();
      propagation.disable();
    };
  }

  // SDK 3 registers logs through @opentelemetry/api. Older log bridges use a separate global.
  const registeredLoggerProvider = logs.getLoggerProvider();
  const ownsLoggerProvider = registeredLoggerProvider !== previousLoggerProvider;
  if (logProcessor && ownsLoggerProvider) legacyLogs.setGlobalLoggerProvider(registeredLoggerProvider);

  if (opts.captureProcessErrors) {
    uninstall = installProcessHandlers(() => {
      void flush().catch(() => {});
    });
  }

  const handle: ForestHandle = {
    options: opts,
    forceFlush: () => bounded(flush(), EXPORT_TIMEOUT_MS + 500),
    shutdown: async () => {
      uninstall();
      if (active === handle) active = undefined;
      if (ownsLoggerProvider) {
        if (legacyLogs.getLoggerProvider() === registeredLoggerProvider) legacyLogs.disable();
        if (logs.getLoggerProvider() === registeredLoggerProvider) logs.disable();
      }
      await bounded(stop(), EXPORT_TIMEOUT_MS + 500);
    },
  };

  active = handle;
  return handle;
}

/** The running handle, if started. */
export function current(): ForestHandle | undefined {
  return active;
}

export async function shutdown(): Promise<void> {
  await active?.shutdown();
}

export async function forceFlush(): Promise<void> {
  await active?.forceFlush();
}

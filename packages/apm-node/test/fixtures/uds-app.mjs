// Emit a span, logs from both OpenTelemetry APIs and a metric over the configured transport.
const dist = process.env.FOREST_APM_TEST_DIST_INDEX;

const { logs, metrics, trace } = await import('@opentelemetry/api');
const { logs: legacyLogs } = await import('@opentelemetry/api-logs');
const { shutdown } = await import(dist);

trace.getTracer('uds-verification').startSpan('uds.span').end();
legacyLogs.getLogger('uds-verification').emit({ body: 'uds log' });
logs.getLogger('uds-verification').emit({ body: 'stable log', attributes: { password: 'sensitive' } });
metrics.getMeter('uds-verification').createCounter('uds.counter').add(1);

await shutdown();

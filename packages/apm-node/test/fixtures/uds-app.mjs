// Emit one span, log and metric over the transport configured by the register import.
const dist = process.env.FOREST_APM_TEST_DIST_INDEX;

const { metrics, trace } = await import('@opentelemetry/api');
const { logs } = await import('@opentelemetry/api-logs');
const { shutdown } = await import(dist);

trace.getTracer('uds-verification').startSpan('uds.span').end();
logs.getLogger('uds-verification').emit({ body: 'uds log' });
metrics.getMeter('uds-verification').createCounter('uds.counter').add(1);

await shutdown();

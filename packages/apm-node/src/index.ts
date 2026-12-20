export { start, shutdown, forceFlush, current, type ForestHandle, type StartOverrides } from './sdk.js';
export { resolveOptions, DEFAULT_ENDPOINT, DEFAULT_SOCKET, DEFAULT_REDACT_KEYS, type ForestOptions, type ResolvedOptions, type RedactCallback, type Transport } from './config.js';
export { recordException, installProcessHandlers, type RecordExceptionOptions } from './exceptions.js';
export { withForestRequest, setUser, type FetchHandler, type WithForestRequestOptions } from './fetch.js';
export { ForestSpanProcessor, mapSpan, classify, type ForestEventType } from './mapping.js';
export { Redactor, REDACTED } from './redact.js';
export { forestResourceAttributes } from './resource.js';
export { nodeInstrumentations, redisCacheHook } from './instrumentations.js';
export { VERSION } from './version.js';

# @versobit/forest-apm-node

Forest APM for **Node.js 22.15.0+, Bun and Deno**. It is a thin preset over the official OpenTelemetry JS SDK. It exports traces, logs and metrics as OTLP/HTTP JSON to the local `forest-agent` — over its Unix socket on Node, or HTTP (`http://127.0.0.1:4318`) when the socket is absent or an explicit endpoint is set. Spans are normalised to the [Forest telemetry contract](../../contracts/telemetry/README.md) (`forest.event.type` = `request` / `outgoing_request` / `query` / `cache`).

## Install

```bash
npm i @versobit/forest-apm-node      # or: bun add @versobit/forest-apm-node / pnpm add @versobit/forest-apm-node
```

## Node.js

Load it before your app so that auto-instrumentation can patch modules as they are imported:

```bash
node --import @versobit/forest-apm-node/register server.js
# or: NODE_OPTIONS="--import @versobit/forest-apm-node/register"
```

You can also put `import '@versobit/forest-apm-node/register';` on the first line of the entry file. That covers CommonJS modules and Node built-ins. Use `--import` when the app loads `pg`/`express`/… through ESM `import`.

Auto-instrumented: `http`/`https` (incoming and outgoing), `undici`/global `fetch`, `pg`, `mysql2`, `ioredis`, `express` and `fastify`. Each instrumentation turns on only when its module is loaded.

Programmatic setup:

```ts
import { start, shutdown } from '@versobit/forest-apm-node';

start({ serviceName: 'shop', sampleRate: 0.5, redactKeys: ['password', 'token', 'ssn'] });
process.on('SIGTERM', () => shutdown().finally(() => process.exit(0)));
```

## Next.js

`instrumentation.ts` in the project root (see `examples/next-instrumentation.ts`):

```ts
export async function register() {
  const { registerForest } = await import('@versobit/forest-apm-node/next');
  await registerForest();
}
```

Only the Node.js runtime is instrumented. Next's own spans are exported and mapped too: the route comes from `next.route`.

## Nuxt / Nitro

```ts
// server/plugins/forest.ts
import forest from '@versobit/forest-apm-node/nitro';
export default defineNitroPlugin(forest);
```

The plugin starts the SDK and records errors from Nitro's `error` hook as unhandled. It also sets `http.route` from the matched route. On presets without Node http instrumentation (Bun, Deno), it opens a `request` span per request.

## Bun / Deno / fetch-style handlers

Node's auto-instrumentation does not hook `Bun.serve` or `Deno.serve`. On those runtimes `start()` uses a lightweight tracer provider with the same exporters, and you wrap your handler:

```ts
import { start, withForestRequest, setUser, recordException } from '@versobit/forest-apm-node';

start();

Bun.serve({
  fetch: withForestRequest(handler, {
    route: (req) => '/users/:id',          // low-cardinality route template
    user: (req) => session(req)?.userId,   // enduser.id
    captureHeaders: ['x-request-id'],
  }),
});
```

The wrapper continues an incoming `traceparent`. It records thrown errors as `forest.exception.handled=false` with an ERROR status and rethrows them. Responses with status 5xx also mark the span ERROR. The same wrapper works for Hono (`withForestRequest(app.fetch)`), Deno and Next route handlers. See `examples/`.

## Exceptions

```ts
import { recordException } from '@versobit/forest-apm-node';

try { await charge(); } catch (e) { recordException(e); /* handled=true, span status untouched */ }
recordException(err, { handled: false }); // span → ERROR
```

- Every `exception` span event carries `forest.exception.handled`. For exceptions recorded by instrumentations, the flag comes from the span status: an ERROR status means the exception escaped.
- Uncaught exceptions are captured through `uncaughtExceptionMonitor`, and unhandled rejections are captured too. Both are recorded as `handled=false`. The process still crashes as it would by default. Set `captureProcessErrors: false` to opt out.

## Configuration

On Node, traces, logs and metrics use the agent's Unix socket at `/run/forest/otlp.sock` (env `FOREST_APM_OTLP_SOCKET`). If that socket is absent the SDK falls back to `http://127.0.0.1:4318`. Setting `endpoint`, `FOREST_APM_OTLP_ENDPOINT` or `OTEL_EXPORTER_OTLP_ENDPOINT` always selects HTTP and takes precedence over the socket. Bun and Deno use HTTP.

| Option | Env | Default |
|---|---|---|
| `enabled` | `FOREST_APM_ENABLED` | `true` |
| `endpoint` | `FOREST_APM_OTLP_ENDPOINT`, `OTEL_EXPORTER_OTLP_ENDPOINT` | `http://127.0.0.1:4318` when the Unix socket is absent |
| `socket` | `FOREST_APM_OTLP_SOCKET` | `/run/forest/otlp.sock` on Node |
| `serviceName` | `FOREST_APM_SERVICE_NAME`, `OTEL_SERVICE_NAME` | `npm_package_name` (the agent overrides it with the site slug) |
| `sampleRate` (root, parent-based) | `FOREST_APM_SAMPLE_RATE` | `1` |
| `autoInstrument` | `FOREST_APM_AUTO_INSTRUMENT` | `true` (Node only) |
| `logs` | `FOREST_APM_LOGS` | `true` |
| `metrics` | `FOREST_APM_METRICS` | `true` (Node only, 60 s interval) |
| `redactKeys` | | `password, token, secret, authorization, cookie, api_key` |
| `redactQueryLiterals` | | `true` |
| `redact(attributes, eventType)` | | none |
| `captureRequestHeaders` | | `['user-agent']` |
| `captureProcessErrors` | | `true` |

Resource identity attributes are read from `FOREST_ORG_ID`, `FOREST_SITE_ID`, `FOREST_SERVER_ID`, `FOREST_DEPLOYMENT_ID` and `FOREST_RELEASE_ID`; `deployment.environment.name` comes from `FOREST_APM_ENVIRONMENT` (falling back to `NODE_ENV`). Deployments inject the identity ids, and the agent also sets them authoritatively.

## Mapping and redaction

The Forest span processor runs before export and does the following:

| Span | `forest.event.type` | Normalised attributes |
|---|---|---|
| SERVER + HTTP | `request` | `http.request.method`, `http.route`, `http.response.status_code`, `url.path` (from old `http.*` names when needed); 5xx → ERROR |
| CLIENT + HTTP | `outgoing_request` | `http.request.method`, `url.full`, `http.response.status_code` |
| `db.system` = sql | `query` | `db.system.name`, `db.query.text`, `db.namespace`, `forest.query.connection` (`host:port`) |
| ioredis key/value commands | `cache` | `forest.cache.op` (`hit`/`miss` from the reply, `write`, `forget`), `forest.cache.key`, `forest.cache.store` |

Redaction then applies:

- Attribute keys that contain a denylisted word (including captured headers) become `[redacted]`.
- The same goes for denylisted query parameters in `url.full`, `url.query` and `http.target`, and for a password in the URL userinfo.
- Quoted SQL literals become `?`.
- Cache keys that contain a denylisted word are redacted.
- Log record attributes are filtered with the same denylist.
- Your `redact` callback runs last. It can change the attributes in place or return a replacement map. A callback that throws is ignored.

## Development

```bash
bun install
bun run typecheck && bun run build   # tsc → dist/*.js + .d.ts
bun test                             # includes a real `node --import dist/register.js` roundtrip
```

## Credits & Attribution

Forest APM for Node.js is maintained by Rylea Stark and VersoBit.

Forest APM for Node.js is a fork of Falak (https://github.com/falak-sh/falak), originally created by Othman Haba and the Falak contributors (including Abdurahman Ibrahem), licensed under the Apache License, Version 2.0. We are grateful for their work.

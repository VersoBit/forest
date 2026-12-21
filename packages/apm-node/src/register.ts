/**
 * Side-effect entry point:
 *
 *   node --import @versobit/forest-apm-node/register server.js
 *   // or first line of your entry file:
 *   import '@versobit/forest-apm-node/register';
 *
 * Configured entirely from FOREST_APM_* settings, FOREST_* identity variables and OTEL_* variables.
 */
import { runtime } from './env.js';
import { start } from './sdk.js';

if (runtime() === 'node') {
  // ESM auto-instrumentation (pg, mysql2, ioredis, express, fastify imported via `import`)
  // needs import-in-the-middle registered before the app's modules load. Node versions whose
  // module.registerHooks() supports the synchronous loader (22.22.3+, 24.11.1+, 25.1+ and 26+)
  // use it; earlier Node and other runtimes keep the existing behaviour.
  try {
    const hooks = await import('import-in-the-middle/register-hooks.mjs');
    if (hooks.supportsSyncHooks()) {
      hooks.register();
    } else {
      const mod = await import('node:module');
      if (typeof mod.register === 'function') {
        mod.register('@opentelemetry/instrumentation/hook.mjs', import.meta.url);
      }
    }
  } catch {
    // Older Node or restricted environment: CJS + builtins are still instrumented.
  }
}

start();

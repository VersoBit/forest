/**
 * Next.js helper. In `instrumentation.ts` at the project root:
 *
 *   export async function register() {
 *     const { registerForest } = await import('@versobit/forest-apm-node/next');
 *     await registerForest();
 *   }
 *
 * Only the Node.js runtime is instrumented; the Edge runtime is skipped. Next.js emits its own
 * OpenTelemetry spans (route handlers, rendering, fetch) which Forest maps and exports.
 */
import type { ForestOptions } from './config.js';
import { env } from './env.js';
import type { ForestHandle } from './sdk.js';

export async function registerForest(options: ForestOptions = {}): Promise<ForestHandle | undefined> {
  if (env().NEXT_RUNTIME !== 'nodejs') return undefined;

  const { start } = await import('./sdk.js');

  // Next bundles its own http server; keep auto-instrumentation for outgoing calls and databases.
  return start({ serviceName: env().FOREST_APM_SERVICE_NAME ?? env().npm_package_name, ...options });
}

export { withForestRequest, setUser } from './fetch.js';
export { recordException } from './exceptions.js';

import type { Attributes } from '@opentelemetry/api';
import { env, runtime } from './env.js';
import type { ResolvedOptions } from './config.js';
import { VERSION } from './version.js';

/** Resource attributes from FOREST_APM_* settings and FOREST_* identity env (the agent sets the ids authoritatively too). */
export function forestResourceAttributes(options: Pick<ResolvedOptions, 'serviceName' | 'resourceAttributes'>): Attributes {
  const e = env();
  const attrs: Attributes = {
    'service.name': options.serviceName ?? 'unknown_service',
    'deployment.environment.name': e.FOREST_APM_ENVIRONMENT ?? e.NODE_ENV,
    'forest.org.id': e.FOREST_ORG_ID,
    'forest.site.id': e.FOREST_SITE_ID,
    'forest.server.id': e.FOREST_SERVER_ID,
    'forest.deployment.id': e.FOREST_DEPLOYMENT_ID,
    'forest.release.id': e.FOREST_RELEASE_ID,
    'process.runtime.name': runtime(),
    'telemetry.sdk.name': 'forest-apm-node',
    'telemetry.sdk.language': 'nodejs',
    'telemetry.sdk.version': VERSION,
    ...options.resourceAttributes,
  };

  for (const key of Object.keys(attrs)) {
    if (attrs[key] === undefined || attrs[key] === '') delete attrs[key];
  }

  return attrs;
}

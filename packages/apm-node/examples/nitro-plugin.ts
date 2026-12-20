// server/plugins/forest.ts (Nuxt 3/4 or standalone Nitro)
import forest from '@versobit/forest-apm-node/nitro';

// defineNitroPlugin is auto-imported by Nitro.
declare const defineNitroPlugin: <T>(plugin: T) => T;

export default defineNitroPlugin(forest);

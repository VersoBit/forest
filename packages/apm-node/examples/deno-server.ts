// deno run --allow-net --allow-env examples/deno-server.ts
// @ts-nocheck — Deno globals / npm: specifiers
import { start, withForestRequest } from 'npm:@versobit/forest-apm-node';

start();

Deno.serve({ port: 3000 }, withForestRequest((req: Request) => new Response('hello from deno'), { route: '/' }));

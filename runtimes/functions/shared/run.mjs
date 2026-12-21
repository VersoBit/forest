// forest-fn-run: one scheduled run of a function, in every JS runtime. Loads /app/$FOREST_ENTRYPOINT and calls its
// scheduled handler:
//
//   export async function scheduled(event) { … }            // or
//   export default { fetch: app.fetch, scheduled(event) { … } }
//
// event = { name, schedule, cron, trigger: "cron" | "manual", scheduledTime }. Exit 0 when it resolves, 1 when it
// throws (the error and its stack are printed, and reported to Insights).
// Telemetry first, so fetch calls made by the run are traced.
import { flush, traceScheduled } from "./telemetry.mjs";
import { entry, loadEntry } from "./entry.mjs";

const env = globalThis.process.env;
const schedule = env.FOREST_SCHEDULE ?? "";
const name = env.FOREST_SCHEDULE_NAME || schedule;
const cron = env.FOREST_SCHEDULE_CRON ?? "";
const trigger = env.FOREST_TRIGGER === "manual" ? "manual" : "cron";

const mod = await loadEntry();
const def = mod.default;
const handler = typeof mod.scheduled === "function" ? mod.scheduled : def?.scheduled;
if (typeof handler !== "function") {
  console.error(`forest: ${entry} has no scheduled handler: add \`export async function scheduled(event) { … }\``);
  globalThis.process.exit(1);
}

const event = { name, schedule, cron, trigger, scheduledTime: Date.now() };
console.log(`forest: running ${name} (${trigger}${cron ? `, ${cron}` : ""})`);
const started = performance.now();
let code = 0;
try {
  await traceScheduled(name, cron, async () => handler.call(def, event));
  console.log(`forest: ${name} finished in ${Math.round(performance.now() - started)}ms`);
} catch (err) {
  console.error(`forest: ${name} failed:`, err);
  code = 1;
}
await flush();
globalThis.process.exit(code);

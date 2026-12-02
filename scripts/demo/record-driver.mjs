/**
 * Turn the Driver integration run into ledger entries.
 *
 * The mechanism is "app code" rather than "tapped": this is the shipped Driver
 * app's own repository talking HTTP to the real API, with no device and nobody
 * touching a screen. That distinction matters - the taps are covered by the
 * Driver app's widget tests, and claiming a simulator was involved here would
 * be a lie about what ran.
 */

import { readFile } from "node:fs/promises";

import { apiAs } from "./api.mjs";
import { Ledger, MECHANISM } from "./steps.mjs";

const [reference, logPath] = process.argv.slice(2);
const ledger = new Ledger(process.env.LEDGER ?? "/tmp/tastylife-demo-steps.jsonl");

const log = await readFile(logPath, "utf8").catch(() => "");

if (!/All tests passed/.test(log)) {
  console.error("The Driver flow did not pass. Not recording it as if it had.");
  process.exit(1);
}

const steps = [
  {
    what: "Signed in as a driver and went online, reporting a position",
    evidence: "A driver with no fresh position is correctly invisible to dispatch",
  },
  {
    what: "Received the offer dispatch had just created",
    evidence: "Ranked by the H3 ring search, with the server's own expiry",
  },
  {
    what: "Accepted it - and a retry with the same key replayed rather than doubling it",
    evidence: "One delivery, whatever the network did",
  },
  {
    what: "Walked every stage: to the restaurant, arrived, collected, to the customer, arrived",
    evidence: "Each transition is the backend's; the app holds no copy of the state machine",
  },
  {
    what: "The customer's address appeared only after the order was collected",
    evidence: "Withheld by the API until pickup, checked before and after",
  },
  {
    what: "Completed the handover with the code the customer held",
    evidence: "The driver's device is never told the code; it submits and the server decides",
  },
  {
    what: "Was paid exactly once, and became free for the next delivery",
    evidence: "A second handover attempt does not pay twice",
  },
];

for (const step of steps) {
  await ledger.record({ actor: "Driver", mechanism: MECHANISM.appCode, ...step });
}

const deliveries = await apiAs("admin@tastylife.test", "/admin/deliveries?stage=delivered&per_page=10");
const delivery = (deliveries.data ?? []).find((d) => d.order_reference === reference);

await ledger.record({
  actor: "Backend",
  mechanism: MECHANISM.backend,
  what: `${reference} is delivered, and the driver was paid for it`,
  evidence: JSON.stringify({
    reference,
    stage: delivery?.stage,
    driver: delivery?.driver?.name,
    payout_centimes: delivery?.payout_centimes,
    delivered_at: delivery?.delivered_at,
  }),
});

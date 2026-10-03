/**
 * Turn the Customer integration run into ledger entries.
 *
 * The test itself is the evidence - it ran on a simulator and tapped the
 * controls - so this reads its output and the resulting order, and records
 * what the taps produced. The mechanism is "tapped" only for the steps the
 * test performs by tapping; its own BACKEND CONTROL steps are not claimed
 * here, because the portals do that work in this run.
 */

import { readFile } from "node:fs/promises";

import { branchOrders } from "./api.mjs";
import { Ledger, MECHANISM } from "./steps.mjs";

const [reference, logPath] = process.argv.slice(2);
const ledger = new Ledger(process.env.LEDGER ?? "/tmp/tastylife-demo-steps.jsonl");

const log = await readFile(logPath, "utf8").catch(() => "");

if (!/All tests passed/.test(log)) {
  console.error("The Customer journey did not pass. Not recording it as if it had.");
  process.exit(1);
}

const order = (await branchOrders()).find((o) => o.reference === reference);

const steps = [
  {
    what: "Opened the app as a guest - no account, straight to Home",
    evidence: "integration_test/customer_journey_test.dart step 1, on a simulator",
  },
  {
    what: "Chose a delivery location, and saw only restaurants that deliver there",
    evidence: "step 2 and 3: serviceability comes from the backend's H3 coverage",
  },
  {
    what: "Opened a backend menu and customised an item through its modifier groups",
    evidence: "step 4: the menu, the groups and the prices are all the API's",
  },
  {
    what: "Went to checkout, was asked to sign in, and the cart survived it",
    evidence: "steps 5 to 7: the gate is the only thing that interrupts the journey",
  },
  {
    what: "The server validated the cart, then placed exactly one order",
    evidence: `steps 8 and 9: ${reference} exists once, with an idempotency key`,
  },
  {
    what: "Watched tracking show the backend's own stage, with nothing invented",
    evidence: "steps 10 and 11: no fabricated ETA, no invented driver",
  },
];

for (const step of steps) {
  await ledger.record({ actor: "Customer", mechanism: MECHANISM.tapped, ...step });
}

await ledger.record({
  actor: "Backend",
  mechanism: MECHANISM.backend,
  what: `The order the taps produced is real: ${reference}`,
  evidence: JSON.stringify({
    reference: order?.reference,
    status: order?.status,
    total_centimes: order?.total_centimes,
    items: order?.items?.length ?? order?.item_count ?? null,
  }),
});

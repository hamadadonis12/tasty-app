/**
 * Record one step from the shell orchestrator.
 *
 *   record-step.mjs <actor> <mechanism> <what> <evidence>
 */

import { Ledger } from "./steps.mjs";

const [actor, mechanism, what, evidence] = process.argv.slice(2);

const ledger = new Ledger(process.env.LEDGER ?? "/tmp/tastylife-demo-steps.jsonl");

await ledger.record({ actor, mechanism, what, evidence });

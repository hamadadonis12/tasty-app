/**
 * The reference of the order the Customer app just placed.
 *
 * Read from the API rather than scraped out of test output: the test prints
 * what it believes it created, and the point of this proof is to check the
 * platform rather than take a client's word for anything.
 */

import { branchOrders } from "./api.mjs";

// The seeded orders are TL-DEMO01..03. Anything else was placed during this
// run, which is what we are looking for.
const placed = (await branchOrders()).filter((o) => !/^TL-DEMO\d+$/.test(o.reference));

if (placed.length === 0) {
  console.error("No customer order was placed during this run.");
  process.exit(1);
}

console.log(placed[0].reference);

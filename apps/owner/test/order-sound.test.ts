import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { shouldRingAgain } from "../src/lib/chime.ts";

/**
 * A waiting order keeps ringing until someone accepts it, like a restaurant
 * tablet: one missed chime must not mean a missed order.
 */
describe("ringing until an order is accepted", () => {
  const every = 15_000;

  it("rings again once the interval has passed and an order still waits", () => {
    assert.equal(shouldRingAgain(1, 0, 15_000, every), true);
    assert.equal(shouldRingAgain(3, 10_000, 40_000, every), true);
  });

  it("does not ring again too soon", () => {
    assert.equal(shouldRingAgain(1, 10_000, 20_000, every), false);
  });

  it("stops once nothing waits", () => {
    assert.equal(shouldRingAgain(0, 0, 999_999, every), false);
  });
});

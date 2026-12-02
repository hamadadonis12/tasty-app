import assert from "node:assert/strict";
import { test } from "node:test";

import { formatFrancs, toCentimes } from "../src/lib/price-input.ts";

test("cents survive a round trip through the price box (NF-121)", () => {
  assert.equal(formatFrancs(1250), "12.50");
  assert.equal(formatFrancs(850000), "8500");
  assert.equal(toCentimes(formatFrancs(1250)), 1250);
  assert.equal(toCentimes("12,5"), 1250);
  assert.equal(toCentimes("8500"), 850000);
});

test("an empty or odd price box is not a price, so nothing is saved", () => {
  assert.equal(toCentimes(""), null);
  assert.equal(toCentimes("12.345"), null);
  assert.equal(toCentimes("abc"), null);
});

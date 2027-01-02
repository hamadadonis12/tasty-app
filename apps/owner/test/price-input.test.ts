import assert from "node:assert/strict";
import { test } from "node:test";

import { formatFrancs, prepProblem, priceProblem, toCentimes } from "../src/lib/price-input.ts";

test("cents survive a round trip through the price box (NF-121)", () => {
  assert.equal(formatFrancs(1250), "12.50");
  assert.equal(formatFrancs(850000), "8 500");
  assert.equal(formatFrancs(3375000), "33 750");
  assert.equal(toCentimes(formatFrancs(3375000)), 3375000);
  assert.equal(toCentimes(formatFrancs(1250)), 1250);
  assert.equal(toCentimes("12,5"), 1250);
  assert.equal(toCentimes("8500"), 850000);
});

test("an empty or odd price box is not a price, so nothing is saved", () => {
  assert.equal(toCentimes(""), null);
  assert.equal(toCentimes("12.345"), null);
  assert.equal(toCentimes("abc"), null);
});

test("each wrong price has its own reason, so the form can say it (report item 13)", () => {
  assert.equal(priceProblem(""), "required");
  assert.equal(priceProblem("", { required: false }), null);
  assert.equal(priceProblem("-500"), "negative");
  assert.equal(priceProblem("12abc"), "notNumber");
  assert.equal(priceProblem("12.345"), "decimals");
  assert.equal(priceProblem("1000000.01"), "tooLarge");
  assert.equal(priceProblem("1 000 000"), null);
  assert.equal(priceProblem("8500,50"), null);
  assert.equal(toCentimes("12 500"), 1_250_000);
});

test("preparation time is whole minutes from 5 to 180", () => {
  assert.equal(prepProblem(""), null);
  assert.equal(prepProblem("", { required: true }), "required");
  assert.equal(prepProblem("4"), "range");
  assert.equal(prepProblem("181"), "range");
  assert.equal(prepProblem("12.5"), "range");
  assert.equal(prepProblem("20"), null);
});

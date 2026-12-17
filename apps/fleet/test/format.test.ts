import assert from "node:assert/strict";
import { test } from "node:test";

import { hourLabel, initials, money, parseAmount, shortRuns } from "../src/lib/format.ts";

test("francs read the Kinshasa way, dollars with cents", () => {
  assert.equal(money(4_200_000, "CDF"), "42 000 FC");
  assert.equal(money(-150_000, "CDF"), "-1 500 FC");
  assert.equal(money(1250, "USD"), "$12.50");
});

test("initials take the first and last name", () => {
  assert.equal(initials("Patrick Mukendi"), "PM");
  assert.equal(initials("Aline"), "A");
  assert.equal(initials(null), "?");
});

test("an hour of the day is a clock time", () => {
  assert.equal(hourLabel(19), "19:00");
  assert.equal(hourLabel(19.5), "19:30");
  assert.equal(hourLabel(24), "24:00");
});

test("short hours are grouped into runs with the worst gap", () => {
  const hours = Array.from({ length: 24 }, (_, hour) => ({ hour, short: 0 }));
  hours[19]!.short = 4;
  hours[20]!.short = 6;
  hours[22]!.short = 1;
  assert.deepEqual(shortRuns(hours), [
    { from: 19, to: 21, count: 6 },
    { from: 22, to: 23, count: 1 },
  ]);
});

test("typed amounts become minor units, or nothing", () => {
  assert.equal(parseAmount("42 000"), 4_200_000);
  assert.equal(parseAmount("12,50"), 1250);
  assert.equal(parseAmount("abc"), null);
  assert.equal(parseAmount("0"), null);
});

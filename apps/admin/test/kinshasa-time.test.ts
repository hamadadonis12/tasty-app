import assert from "node:assert/strict";
import { test } from "node:test";

import { fromKinshasaInput, toKinshasaInput, unchangedFromInput } from "../src/lib/kinshasa-time.ts";

test("an instant shows as Kinshasa local time in the edit form (AP-13, G-164)", () => {
  assert.equal(toKinshasaInput("2026-12-02T23:30:00Z"), "2026-12-03T00:30");
  assert.equal(toKinshasaInput("2026-12-03T00:30:00+01:00"), "2026-12-03T00:30");
  assert.equal(toKinshasaInput(null), "");
  assert.equal(toKinshasaInput(undefined), "");
  assert.equal(toKinshasaInput("not a date"), "");
});

test("a typed time is read as Kinshasa time, not the server's or the browser's (AP-15, G-164)", () => {
  // 10:00 in Kinshasa is 09:00 UTC, whatever zone this test runs in.
  assert.equal(fromKinshasaInput("2026-12-24T10:00"), "2026-12-24T09:00:00.000Z");
  assert.equal(fromKinshasaInput("2026-12-24T10:00:30"), "2026-12-24T09:00:30.000Z");
  // Just after midnight in Kinshasa is still the day before in UTC.
  assert.equal(fromKinshasaInput("2027-01-01T00:15"), "2026-12-31T23:15:00.000Z");
});

test("something that is not a date is refused rather than sent (NF-146)", () => {
  for (const bad of ["", "tomorrow", "2026-12-24", "2026-12-24 10:00", "2026-13-40T10:00", "2026-12-24T10:00Z"]) {
    assert.equal(fromKinshasaInput(bad), null, bad);
  }
});

test("reading a box back gives the instant it was filled with, to the minute", () => {
  for (const iso of ["2026-12-02T23:30:00.000Z", "2026-06-15T08:05:00.000Z", "2027-02-28T23:59:00.000Z"]) {
    assert.equal(fromKinshasaInput(toKinshasaInput(iso)), iso);
  }
});

test("an untouched box is recognised, so it is not sent back rounded to the minute (G-164)", () => {
  // A promotion that started at 10:00:45 Kinshasa time shows as 10:00.
  const original = "2026-12-24T09:00:45Z";
  assert.equal(unchangedFromInput("2026-12-24T10:00", original), true);
  assert.equal(unchangedFromInput("2026-12-24T11:00", original), false);
  // No end before, still no end.
  assert.equal(unchangedFromInput("", null), true);
  assert.equal(unchangedFromInput("", ""), true);
  // An end removed, or added.
  assert.equal(unchangedFromInput("", original), false);
  assert.equal(unchangedFromInput("2026-12-24T10:00", null), false);
});

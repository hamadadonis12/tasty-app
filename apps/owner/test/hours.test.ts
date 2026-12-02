import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { findProblems, toPayload, toShifts } from "../src/lib/hours.ts";
import { en, fr } from "../src/lib/i18n/messages.ts";
import { WEEKDAYS } from "../src/lib/types.ts";

/**
 * Opening hours: the day numbering must match the API, and a day may have
 * several shifts (audit OP-05 and the Sunday/Monday finding).
 */
describe("day numbering", () => {
  it("uses 0 = Monday like the API", () => {
    assert.equal(WEEKDAYS[0], "Monday");
    assert.equal(WEEKDAYS[6], "Sunday");
    assert.equal(en["weekday.0"], "Monday");
    assert.equal(en["weekday.6"], "Sunday");
    assert.equal(fr["weekday.0"], "Lundi");
    assert.equal(fr["weekday.6"], "Dimanche");
  });
});

describe("split shifts", () => {
  const api = [
    { weekday: 0, opens_at: "18:00:00", closes_at: "23:00:00" },
    { weekday: 0, opens_at: "11:00:00", closes_at: "15:00:00" },
    { weekday: 4, opens_at: "19:00", closes_at: "02:00" },
  ];

  it("keeps every shift of a day through a load and save", () => {
    const payload = toPayload(toShifts(api));

    assert.deepEqual(payload, [
      { weekday: 0, opens_at: "11:00", closes_at: "15:00" },
      { weekday: 0, opens_at: "18:00", closes_at: "23:00" },
      { weekday: 4, opens_at: "19:00", closes_at: "02:00" },
    ]);
  });

  it("drops blank rows, which mean the day is closed", () => {
    const shifts = [...toShifts(api), { weekday: 2, opens_at: "", closes_at: "", key: "x" }];
    assert.equal(toPayload(shifts).length, 3);
  });

  it("accepts lunch and dinner, and a shift past midnight", () => {
    assert.deepEqual(findProblems(toShifts(api)), []);
  });

  it("refuses overlapping shifts", () => {
    const shifts = toShifts([
      { weekday: 1, opens_at: "11:00", closes_at: "15:00" },
      { weekday: 1, opens_at: "14:00", closes_at: "22:00" },
    ]);
    assert.deepEqual(findProblems(shifts), [{ weekday: 1, problem: "overlap" }]);
  });

  it("refuses the same opening and closing time", () => {
    const shifts = toShifts([{ weekday: 3, opens_at: "10:00", closes_at: "10:00" }]);
    assert.deepEqual(findProblems(shifts), [{ weekday: 3, problem: "sameTime" }]);
  });

  it("refuses a shift with only one time filled in", () => {
    const shifts = [{ weekday: 5, opens_at: "10:00", closes_at: "", key: "a" }];
    assert.deepEqual(findProblems(shifts), [{ weekday: 5, problem: "incomplete" }]);
  });
});

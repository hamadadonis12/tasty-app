import assert from "node:assert/strict";
import { before, beforeEach, describe, it } from "node:test";

import { apiCalls, cookieJar, resetNext, revalidated } from "./support/next.ts";

/**
 * Restaurant ops (opening hours per channel, special days, busy and pause,
 * automatic acceptance, menus per branch): the countdown, the one-chime
 * rule for automatically accepted orders, and what each action sends.
 */
let ops: typeof import("../src/lib/ops-actions.ts");
let countdown: typeof import("../src/lib/countdown.ts");
let print: typeof import("../src/lib/kitchen-print.ts");

before(async () => {
  ops = await import("../src/lib/ops-actions.ts");
  countdown = await import("../src/lib/countdown.ts");
  print = await import("../src/lib/kitchen-print.ts");
});

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_owner_session", { value: "tok-1" });
});

const last = () => apiCalls[apiCalls.length - 1];

describe("the countdown", () => {
  it("counts down from the end time and never below zero", () => {
    const now = Date.parse("2026-12-03T09:00:00Z");
    assert.equal(countdown.secondsLeft("2026-12-03T09:30:00+00:00", now), 1800);
    assert.equal(countdown.secondsLeft("2026-12-03T08:00:00+00:00", now), 0);
    assert.equal(countdown.secondsLeft(null, now), null);
  });

  it("reads like a clock", () => {
    assert.equal(countdown.clock(42), "0:42");
    assert.equal(countdown.clock(12 * 60 + 4), "12:04");
    assert.equal(countdown.clock(3600 + 5 * 60 + 9), "1:05:09");
  });
});

describe("orders accepted automatically", () => {
  it("rings for nothing on the first look, then once per new order", () => {
    const first = print.arrivals(null, ["a", "b"]);
    assert.deepEqual(first.fresh, []);

    const second = print.arrivals(first.seen, ["c", "a", "b"]);
    assert.deepEqual(second.fresh, ["c"]);

    // The same list again: no second chime for the same order.
    assert.deepEqual(print.arrivals(second.seen, ["c", "a", "b"]).fresh, []);
  });
});

describe("what the actions send", () => {
  it("busy for N minutes until the end of service", async () => {
    await ops.goBusy("b-1", 30);
    assert.equal(last().method, "PUT");
    assert.equal(last().path, "/owner/branches/b-1/busy");
    assert.deepEqual(last().body, { extra_minutes: 30 });
    assert.ok(revalidated.includes("/hours"));
  });

  it("pauses for minutes, for the rest of the day, and resumes", async () => {
    await ops.pauseBranch("b-1", 15, "key-1");
    assert.deepEqual(last().body, { minutes: 15 });
    assert.equal(last().headers["idempotency-key"], "key-1");

    await ops.pauseBranch("b-1", null);
    assert.deepEqual(last().body, { until: "end_of_day" });

    await ops.resumeBranch("b-1");
    assert.equal(last().method, "DELETE");
    assert.equal(last().path, "/owner/branches/b-1/pause");
  });

  it("saves a week for one channel", async () => {
    await ops.saveChannelHours("b-1", "delivery", [{ weekday: 0, opens_at: "11:00", closes_at: "21:00" }]);
    assert.deepEqual(last().body, { channel: "delivery", hours: [{ weekday: 0, opens_at: "11:00", closes_at: "21:00" }] });
  });

  it("sends a closed special day without slots, and an open one with them", async () => {
    await ops.saveSpecialDay("b-1", { date: "2026-12-25", channel: "all", closed: true, slots: [{ opens_at: "", closes_at: "" }], note: " " });
    assert.deepEqual(last().body, { date: "2026-12-25", channel: "all", closed: true, note: null });

    await ops.saveSpecialDay("b-1", { date: "2026-12-26", channel: "pickup", closed: false, slots: [{ opens_at: "10:00", closes_at: "14:00" }], note: "Match" });
    assert.deepEqual(last().body, { date: "2026-12-26", channel: "pickup", closed: false, slots: [{ opens_at: "10:00", closes_at: "14:00" }], note: "Match" });

    await ops.removeSpecialDay("b-1", "2026-12-26", "pickup");
    assert.equal(last().path, "/owner/branches/b-1/special-days/2026-12-26?channel=pickup");
  });

  it("switches automatic acceptance with its channels and preparation time", async () => {
    await ops.saveAutoAccept("b-1", { enabled: true, channels: ["delivery"], preparation_minutes: 25 });
    assert.equal(last().path, "/owner/branches/b-1/auto-accept");
    assert.deepEqual(last().body, { enabled: true, channels: ["delivery"], preparation_minutes: 25 });
  });

  it("copies a menu for this branch, gives it to branches and sets a branch price", async () => {
    await ops.copyMenu("b-1", "m-1", true, "k-2");
    assert.equal(last().path, "/owner/branches/b-1/menus/m-1/copy");
    assert.deepEqual(last().body, { for_branch: true });

    await ops.assignMenu("b-1", "m-1", ["b-1", "b-2"]);
    assert.deepEqual(last().body, { branch_ids: ["b-1", "b-2"] });

    await ops.setBranchPrice("b-1", "i-1", null);
    assert.equal(last().path, "/owner/branches/b-1/menu/items/i-1/branch-price");
    assert.deepEqual(last().body, { price_centimes: null });
    assert.ok(revalidated.includes("/menu"));
  });
});

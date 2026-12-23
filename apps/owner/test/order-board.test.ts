import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { boardColumn, groupForBoard, isStuck, STUCK_AFTER_HOURS } from "../src/lib/order-board.ts";

describe("the live order board", () => {
  it("puts each kitchen stage in its column", () => {
    assert.equal(boardColumn("placed"), "new");
    assert.equal(boardColumn("accepted"), "preparing");
    assert.equal(boardColumn("preparing"), "preparing");
    assert.equal(boardColumn("ready"), "ready");
    assert.equal(boardColumn("dispatched"), "ready");
    assert.equal(boardColumn("picked_up"), "out");
    assert.equal(boardColumn("delivered"), null);
  });

  it("keeps the oldest order at the top and never drops an order it does not know", () => {
    const { columns, other } = groupForBoard([
      { id: "b", status: "placed", placed_at: "2026-12-12T10:05:00Z" },
      { id: "a", status: "placed", placed_at: "2026-12-12T10:00:00Z" },
      { id: "c", status: "something_new", placed_at: null },
    ], Date.parse("2026-12-12T10:30:00Z"));

    assert.deepEqual(columns.new.map((o) => o.id), ["a", "b"]);
    assert.deepEqual(other.map((o) => o.id), ["c"]);
  });
});

describe("orders stuck for more than a day", () => {
  const now = Date.parse("2026-12-23T18:00:00Z");

  it("takes them off the lanes and lists them apart", () => {
    const { columns, stuck } = groupForBoard(
      [
        { id: "old", status: "preparing", placed_at: "2026-12-20T17:00:00Z" },
        { id: "today", status: "preparing", placed_at: "2026-12-23T17:30:00Z" },
      ],
      now,
    );
    assert.deepEqual(columns.preparing.map((o) => o.id), ["today"]);
    assert.deepEqual(stuck.map((o) => o.id), ["old"]);
  });

  it(`counts from ${STUCK_AFTER_HOURS} hours after the order was placed`, () => {
    assert.equal(isStuck("2026-12-22T18:00:01Z", now), false);
    assert.equal(isStuck("2026-12-22T18:00:00Z", now), true);
    assert.equal(isStuck(null, now), false);
  });
});

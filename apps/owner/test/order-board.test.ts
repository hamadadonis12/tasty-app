import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { boardColumn, groupForBoard } from "../src/lib/order-board.ts";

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
    ]);

    assert.deepEqual(columns.new.map((o) => o.id), ["a", "b"]);
    assert.deepEqual(other.map((o) => o.id), ["c"]);
  });
});

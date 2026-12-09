import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { ORDER_TABS, orderFilter } from "../src/lib/order-tabs.ts";
import { en, fr } from "../src/lib/i18n/messages.ts";

describe("the order list tabs (G-124)", () => {
  it("lists orders for later apart from the live ones", () => {
    assert.deepEqual([...ORDER_TABS], ["live", "scheduled", "delivered", "cancelled"]);
    assert.equal(orderFilter("live"), "live=1");
    assert.equal(orderFilter("scheduled"), "scheduled=1");
    assert.equal(orderFilter("delivered"), "status=delivered");
  });

  it("has a label and an empty message for every tab in both languages", () => {
    for (const tab of ORDER_TABS) {
      for (const dict of [en, fr] as Record<string, string>[]) {
        assert.ok(dict[`orders.tab.${tab}`], `orders.tab.${tab}`);
        assert.ok(dict[`orders.empty.${tab}`], `orders.empty.${tab}`);
      }
    }
  });
});

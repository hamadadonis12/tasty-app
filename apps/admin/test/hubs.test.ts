import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { HUBS, hubsFor, placeOf } from "../src/lib/hubs.ts";

/** The admin menu of the portal redesign: five sections, eleven entries, every old page still reachable. */
describe("the admin menu", () => {
  it("has the design's five sections and eleven entries", () => {
    assert.equal(HUBS.length, 5);
    assert.equal(HUBS.flatMap((s) => s.hubs).length, 11);
  });

  it("keeps every page reachable exactly once", () => {
    const hrefs = HUBS.flatMap((s) => s.hubs.flatMap((h) => h.pages.map((p) => p.href)));
    assert.equal(new Set(hrefs).size, hrefs.length);
    for (const page of ["/network", "/audit", "/fleets", "/wallet", "/disputes", "/delivery-failures", "/integrations"]) {
      assert.ok(hrefs.includes(page), page);
    }
  });

  it("shows only what the account may open, and nothing when its permissions are unknown", () => {
    const menu = hubsFor(["admin.dashboard.view", "admin.network.manage"]);
    assert.deepEqual(
      menu.map((s) => s.hubs.map((h) => [h.key, h.pages.map((p) => p.href)])),
      [[["overview", ["/"]]], [["platform", ["/network"]]]],
    );
    assert.deepEqual(hubsFor(null), []);
  });

  it("finds the entry and page for a deeper address", () => {
    const place = placeOf("/drivers/documents", HUBS);
    assert.equal(place?.hub.key, "drivers");
    assert.equal(place?.href, "/drivers/documents");
    assert.equal(placeOf("/orders/abc", HUBS)?.hub.key, "orders");
    assert.equal(placeOf("/", HUBS)?.hub.key, "overview");
  });
});

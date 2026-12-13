import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { allowed, menuFor } from "../src/lib/menu.ts";

/** Staging report fixes in the admin console that can be tested without a browser. */
describe("the menu shows only pages the account may open (finding 3)", () => {
  const sections = [
    { group: "ops", items: [{ href: "/", needs: "admin.dashboard.view" }, { href: "/status-page", needs: "admin.status_page.manage" }] },
    { group: "platform", items: [{ href: "/network", needs: "admin.network.manage" }, { href: "/zones", needs: "admin.city.manage" }] },
    { group: "people", items: [{ href: "/emails", needs: ["admin.owner.manage", "admin.audit.view"] }] },
  ];

  it("drops pages and empty groups the permissions do not cover", () => {
    const menu = menuFor(sections, ["admin.dashboard.view", "admin.status_page.manage"]);
    assert.deepEqual(menu.map((s) => s.items.map((i) => i.href)), [["/", "/status-page"]]);
  });

  it("accepts any one of several permissions", () => {
    assert.equal(allowed(["admin.owner.manage", "admin.audit.view"], ["admin.audit.view"]), true);
    assert.equal(allowed(["admin.owner.manage", "admin.audit.view"], ["admin.order.view"]), false);
  });

  it("shows nothing, not everything, when the account could not be read", () => {
    assert.deepEqual(menuFor(sections, null), []);
  });
});

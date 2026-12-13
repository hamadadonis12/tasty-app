import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { allowed, menuFor } from "../src/lib/menu.ts";
import { reasonLabel } from "../src/lib/labels.ts";
import { translatorFor } from "../src/lib/i18n/translate.ts";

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

describe("order history in plain words (P12)", () => {
  it("words the codes the system writes and leaves a typed reason alone", () => {
    const t = translatorFor("en");
    assert.equal(reasonLabel(t, "historyReason", "auto_accepted"), "Accepted automatically: this branch accepts orders by itself");
    assert.equal(reasonLabel(translatorFor("fr"), "historyReason", "payment_not_received"), "Paiement non reçu à temps");
    assert.equal(reasonLabel(t, "historyReason", "Customer called, wrong address"), "Customer called, wrong address");
    assert.equal(reasonLabel(t, "historyReason", null), "—");
  });
});

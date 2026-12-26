/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** Cities, team and settings, as the portal redesign draws it (Dec 2026). */
type Page = () => Promise<React.ReactElement>;
let PlatformPage: Page;
before(async () => {
  PlatformPage = (await import("../src/app/(console)/platform/page.tsx")).default as unknown as Page;
});
let view: Rendered | null = null;
beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_admin_session", { value: "tok-1" });
  cookieJar.set("tastylife_lang", { value: "en" });
});
afterEach(async () => {
  await view?.unmount();
  view = null;
});

const board = {
  city: { id: "k-1", name: "Kinshasa" },
  zones: [{ id: "z-1", name: "Gombe", active: true, fee_minor: 150000 }, { id: "z-2", name: "Masina", active: false, fee_minor: 250000 }],
  busy_fee: { name: "Rain", type: "percent", value: 2000 },
  rules: { refund_approval_minor: 2500000, no_driver_cancel_minutes: 25, driver_cash_limit_minor: 5000000, wallet_topups: false, settlement_weekday: 1, environment: "production" },
  services: { push: "working", sms: "not_set_up", mobile_money: "working" },
};
const me = (permissions: string[]) => ({ body: { data: { user: { name: "Aline", role: "tastylife_admin", permissions } } } });

describe("cities, team and settings", () => {
  it("shows the zones, team, rules, the last changes and the services", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/auth/me")) return me(["admin.city.manage", "admin.administrator.manage", "admin.audit.view", "admin.feature.manage"]);
      if (call.path === "/admin/team") return { body: { data: [{ id: "u-1", name: "Aline Tshibangu", roles: [{ id: "r-1", key: "super", name: "Super admin" }], two_factor_enabled: true, suspended: false }] } };
      if (call.path.startsWith("/admin/audit-logs")) return { body: { data: [{ id: "a-1", action: "refunds.downloaded", actor: "Aline Tshibangu", actor_role: null, subject_type: null, subject_label: null, reason: null, before: null, after: null, ip_address: null, created_at: "2026-12-26T18:41:00Z" }], meta: { per_page: 6, current_page: 1 } } };
      return { body: { data: board } };
    });
    view = await render(await PlatformPage());
    const text = view.text();

    assert.match(text, /Kinshasa zones/);
    assert.match(text, /1 500 FC/);
    assert.match(text, /\+20% now/);
    assert.match(text, /Super admin/);
    assert.match(text, /Two-step sign-in is on for everyone/);
    assert.match(text, /25 000 FC/);
    assert.match(text, /25 min/);
    assert.match(text, /50 000 FC/);
    assert.match(text, /every Monday/);
    assert.match(text, /Aline T\./);
    assert.match(text, /Not set up/);
  });

  it("leaves out the team and the audit log for an administrator not allowed them", async () => {
    apiAnswers((call) => (call.path.startsWith("/auth/me") ? me(["admin.city.manage"]) : { body: { data: board } }));
    view = await render(await PlatformPage());
    assert.ok(!apiCalls.some((c) => c.path === "/admin/team" || c.path.startsWith("/admin/audit-logs")));
    assert.doesNotMatch(view.text(), /Audit log/);
    assert.doesNotMatch(view.text(), /Invite/);
  });
});

/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** Drivers and delivery companies on one page (portal redesign, Dec 2026). */
type Page = (props: { searchParams: Promise<Record<string, string>> }) => Promise<React.ReactElement>;
let DriversPage: Page;
before(async () => {
  DriversPage = (await import("../src/app/(console)/drivers/page.tsx")).default as unknown as Page;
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

const FLEET = "66666666-6666-4666-8666-666666666666";

describe("drivers and delivery companies", () => {
  it("shows a card per company, the views with counts, and each driver's state, earnings and cash", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/auth/me")) return { body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions: ["admin.driver.view", "admin.driver.kyc.decide"] } } } };
      return {
        body: {
          data: [
            { id: "d-1", name: "Jean Mukendi", company: "Kin Express", vehicle: "moto", now: "delivering", rating: 4.8, earned_month_minor: 241000000, cash_minor: 1260000, cash_over_limit: false, kyc_status: "approved" },
            { id: "d-2", name: "Serge Bolamba", company: null, vehicle: "moto", now: "suspended", rating: 3.9, earned_month_minor: 0, cash_minor: 4800000, cash_over_limit: true, kyc_status: "suspended" },
          ],
          meta: {
            page: 1, per_page: 50, total: 2,
            counts: { all: 83, online: 67, delivering: 41, cash: 9, suspended: 2 },
            companies: [
              { id: FLEET, name: "Kin Express", status: "active", drivers: 15, online: 11, rating: 4.7, on_time_percent: 96 },
              { id: null, name: null, status: "active", drivers: 40, online: 34, rating: 4.6, on_time_percent: 92 },
            ],
            documents_to_check: 5,
            currency: "CDF",
          },
        },
      };
    });
    view = await render(await DriversPage({ searchParams: Promise.resolve({ company: FLEET }) }));
    const text = view.text();

    assert.match(apiCalls.find((c) => c.path.startsWith("/admin/drivers/board"))!.path, new RegExp(`company=${FLEET}`));
    assert.match(text, /Documents to check 5/);
    assert.match(text, /15 drivers · 11 online/);
    assert.match(text, /96%/);
    assert.match(text, /TastyLife Logistics/);
    assert.match(text, /Delivering 41/);
    assert.match(text, /Cash to hand in 9/);
    assert.match(text, /Jean Mukendi/);
    assert.match(text, /2 410 000 FC/);
    assert.match(text, /48 000 FC/);
    assert.ok([...view.container.querySelectorAll("button")].some((b) => b.textContent === "Lift"), "a suspended driver can be let back");
    assert.ok(view.get('a[href="/drivers/d-1"]'));
  });
});

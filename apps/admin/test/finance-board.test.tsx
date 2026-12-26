/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** Finance and payouts, as the portal redesign draws it (Dec 2026). */
type Page = (props: { searchParams: Promise<Record<string, string>> }) => Promise<React.ReactElement>;
let FinancePayoutsPage: Page;
before(async () => {
  FinancePayoutsPage = (await import("../src/app/(console)/finance/payouts/page.tsx")).default as unknown as Page;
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
  period: "week", from: "2026-12-20T00:00:00+01:00", to: "2026-12-26T18:00:00+01:00", currency: "CDF",
  money_in_minor: 4960000000, money_in_before_minor: 4350000000, revenue_minor: 790000000, revenue_before_minor: 700000000, orders: 900,
  by_day: ["2026-12-20", "2026-12-21", "2026-12-22", "2026-12-23", "2026-12-24", "2026-12-25", "2026-12-26"].map((date, i) => ({ date, sales_minor: (i + 1) * 100000000, owed_minor: (i + 1) * 85000000 })),
  to_pay_minor: 4870000000, to_pay_count: 391, next_statements_on: "2026-12-28",
  payout_runs: [
    { party: "restaurant", statements: 388, amount_minor: 4260000000, companies: null },
    { party: "fleet", statements: 3, amount_minor: 610000000, companies: 3 },
    { party: "driver", statements: 0, amount_minor: 0, companies: null },
  ],
  refund_charges: { count: 17, amount_minor: 41260000 },
  cash: { held_minor: 184000000, drivers: 9, over_hours: 9, hours: 24, longest: [{ driver_id: "d-1", name: "Serge Bolamba", held_minor: 4800000, since: "2026-12-23T08:00:00Z" }] },
  providers: [{ method: "mpesa", payments: 120, amount_minor: 410000000, state: "working" }, { method: "orange_money", payments: 40, amount_minor: 120000000, state: "failing" }],
  cash_today_minor: 90000000,
};

describe("finance and payouts", () => {
  it("shows money in, revenue, payouts, cash with drivers, the runs and the providers", async () => {
    apiAnswers((call) => (call.path.startsWith("/auth/me") ? { body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions: ["admin.finance.manage"] } } } } : { body: { data: board } }));
    view = await render(await FinancePayoutsPage({ searchParams: Promise.resolve({ period: "nope" }) }));
    const text = view.text();

    assert.equal(apiCalls.find((c) => c.path.startsWith("/admin/finance"))!.path, "/admin/finance/board");
    assert.match(text, /Money in this week/);
    assert.match(text, /49\.6 M FC/);
    assert.match(text, /14% vs last week/);
    assert.match(text, /15\.9% of sales/);
    assert.match(text, /391 payouts/);
    assert.match(text, /9 drivers over 24 h/);
    assert.match(text, /388 statements/);
    assert.match(text, /3 companies/);
    assert.match(text, /Ready to send/);
    assert.match(text, /412 600 FC/);
    assert.match(text, /Serge Bolamba/);
    assert.match(text, /M-Pesa/);
    assert.match(text, /Failing/);
    assert.ok(view.get('a[href^="/downloads/finance-overview?from=2026-12-20"]'));
  });

  it("asks the API for the month", async () => {
    apiAnswers((call) => (call.path.startsWith("/auth/me") ? { body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions: [] } } } } : { body: { data: { ...board, period: "month" } } }));
    view = await render(await FinancePayoutsPage({ searchParams: Promise.resolve({ period: "month" }) }));
    assert.equal(apiCalls.find((c) => c.path.startsWith("/admin/finance"))!.path, "/admin/finance/board?period=month");
    assert.match(view.text(), /Money in this month/);
  });
});

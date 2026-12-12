/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";
import { cashLimitRule, majorText } from "../src/lib/cash-limit-rule.ts";

/**
 * Driver cash limit in the console (enterprise gaps B2): the city's limit
 * and warning, typed in francs and sent in centimes; and the finance list
 * of drivers to call in with cash.
 */
let FinancePage: typeof import("../src/app/(console)/finance/page.tsx").default;
let CitiesPage: typeof import("../src/app/(console)/cities/page.tsx").default;

before(async () => {
  FinancePage = (await import("../src/app/(console)/finance/page.tsx")).default;
  CitiesPage = (await import("../src/app/(console)/cities/page.tsx")).default;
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

const city = {
  id: "11111111-1111-1111-1111-111111111111",
  code: "kinshasa",
  name: "Kinshasa",
  country_code: "CD",
  timezone: "Africa/Kinshasa",
  currency: "CDF",
  support: { phone: null, email: null, whatsapp: null },
  active: true,
  is_default: true,
  districts: [],
  zones: [],
  restaurants: 3,
  drivers: 9,
  cash_limit_minor: 15_000_000,
  cash_warning_minor: null,
  cash_hand_in_note: "Bureau de Gombe",
  cash_limit_in_force: { currency: "CDF", limit_minor: 15_000_000, warning_minor: 12_000_000, limit_from_city: true },
};

describe("a city's cash limit from the form", () => {
  const form = (values: Record<string, string>) => {
    const f = new FormData();
    for (const [k, v] of Object.entries(values)) f.set(k, v);
    return f;
  };

  it("reads francs as typed and sends centimes; empty follows the platform", () => {
    assert.deepEqual(cashLimitRule(form({ cash_limit: "150 000", cash_warning: "", cash_hand_in_note: "  Gombe  " })), {
      fields: { cash_limit_minor: 15_000_000, cash_warning_minor: null, cash_hand_in_note: "Gombe" },
      invalid: false,
    });
    assert.deepEqual(cashLimitRule(form({ cash_limit: "1500,50" })).fields, { cash_limit_minor: 150_050 });
  });

  it("refuses an amount it cannot read rather than sending no limit, and leaves out boxes not shown", () => {
    assert.equal(cashLimitRule(form({ cash_limit: "lots" })).invalid, true);
    assert.equal(cashLimitRule(form({ cash_limit: "0" })).invalid, true);
    assert.deepEqual(cashLimitRule(form({})), { fields: {}, invalid: false });
  });

  it("puts centimes back into the box as francs", () => {
    assert.equal(majorText(15_000_000), "150000");
    assert.equal(majorText(150_050), "1500.50");
    assert.equal(majorText(null), "");
  });
});

describe("the console pages", () => {
  it("shows the city's limit boxes and what is in force", async () => {
    apiAnswers((call) =>
      call.path === "/admin/cities"
        ? { body: { data: [city] } }
        : { body: { data: { currencies: ["CDF", "USD"], current: [], history: [] } } },
    );

    view = await render(await CitiesPage());

    assert.equal((view.get('input[name="cash_limit"]') as HTMLInputElement).value, "150000");
    assert.equal((view.get('input[name="cash_hand_in_note"]') as HTMLInputElement).value, "Bureau de Gombe");
    assert.match(view.get('[data-testid="cash-limit-in-force"]').textContent ?? "", /no cash orders above/);
  });

  it("lists drivers to call in with cash on the finance page", async () => {
    apiAnswers((call) => {
      if (call.path === "/admin/drivers/cash-limits") {
        return {
          body: {
            data: [
              { driver_id: "d-1", name: "Patrick", level: "over", currency: "CDF", held_minor: 20_000_000, limit_minor: 15_000_000, warning_minor: 12_000_000, over_by_minor: 5_000_000, to_hand_in_minor: 8_000_000, last_hand_in_at: null },
            ],
          },
        };
      }
      if (call.path === "/admin/cities") return { body: { data: [city] } };
      return { body: { data: [], meta: {} } };
    });

    view = await render(await FinancePage({ searchParams: Promise.resolve({}) }));

    assert.match(view.text(), /Drivers to call in with cash/);
    assert.match(view.text(), /Patrick/);
    assert.match(view.text(), /No cash orders/);
    assert.match(view.text(), /Never/);
  });

  it("keeps the finance page when the list cannot be read", async () => {
    apiAnswers((call) => {
      if (call.path === "/admin/drivers/cash-limits") return { status: 403, body: { error: { code: "FORBIDDEN", message: "No" } } };
      if (call.path === "/admin/cities") return { body: { data: [city] } };
      return { body: { data: [], meta: {} } };
    });

    view = await render(await FinancePage({ searchParams: Promise.resolve({}) }));

    assert.doesNotMatch(view.text(), /Drivers to call in with cash/);
    assert.match(view.text(), /Statements/);
  });
});

/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/**
 * The customer wallet in the console (docs/ops/wallet.md): the licence
 * notice on the settings page, money held and transfers with the reversal
 * button, a customer's wallet with the correction form, and what the
 * actions send.
 */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let WalletPage: Page<{ searchParams: Promise<{ from?: string; to?: string; status?: string }> }>;
let SettingsPage: Page<Record<string, never>>;
let CustomerWalletPage: Page<{ params: Promise<{ customer: string }> }>;
let actions: typeof import("../src/lib/wallet-actions.ts");

before(async () => {
  WalletPage = (await import("../src/app/(console)/wallet/page.tsx")).default as unknown as typeof WalletPage;
  SettingsPage = (await import("../src/app/(console)/wallet/settings/page.tsx")).default as unknown as typeof SettingsPage;
  CustomerWalletPage = (await import("../src/app/(console)/wallet/customers/[customer]/page.tsx")).default as unknown as typeof CustomerWalletPage;
  actions = await import("../src/lib/wallet-actions.ts");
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

function form(fields: Record<string, string>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) data.set(key, value);
  return data;
}

const last = () => apiCalls[apiCalls.length - 1];

const settings = {
  enabled: false, topups_enabled: false, transfers_enabled: false, pay_with_wallet_enabled: true, currency: "CDF",
  max_balance_centimes: 200_000_000,
  topup: { min_centimes: 100_000, max_centimes: 50_000_000, daily_max_centimes: 100_000_000 },
  transfer: {
    min_centimes: 50_000, max_centimes: 20_000_000, daily_max_centimes: 50_000_000, monthly_max_centimes: 300_000_000,
    daily_count: 10, daily_recipients: 5, hourly_count: 5, min_account_age_days: 1, review_above_centimes: 10_000_000,
    confirm_minutes: 10, confirm_attempts: 3,
  },
  adjustment_max_centimes: 50_000_000,
};

const transfer = {
  id: "11111111-1111-1111-1111-111111111111", status: "completed", direction: "sent", amount_centimes: 250_000, currency: "CDF",
  note: "Pour le repas", sender: { id: "c-1", name: "Alice M." }, recipient: { id: "c-2", name: "Bob K." }, device: "abcdef…",
  created_at: "2026-12-16T09:00:00Z", confirmed_at: "2026-12-16T09:01:00Z", reversed_at: null, reversal_reason: null,
};

describe("the wallet pages", () => {
  it("puts the e-money licence notice above the switches", async () => {
    apiAnswers(() => ({ body: { data: { settings, licence_notice: "x", money_held: false } } }));

    view = await render(await SettingsPage({}));
    const text = view.text();

    assert.match(text, /e-money licence is needed/);
    assert.match(text, /Banque Centrale du Congo/);
    assert.equal(view.get('input[name="transfers_enabled"]')?.hasAttribute("checked") ?? false, false);
    // Amounts are shown in francs.
    assert.equal(view.get('input[name="transfer.max_centimes"]')?.getAttribute("value"), "200 000");
  });

  it("shows the money held, the flows and a reverse button on completed transfers", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/wallet/report")) {
        return {
          body: {
            data: {
              from: "2026-11-16T00:00:00Z", to: "2026-12-16T23:59:59Z",
              held: [{ currency: "CDF", customer_money_held_centimes: 750_000, customers_with_money: 2 }],
              platform_accounts: [{ account: "topups", currency: "CDF", balance_centimes: -750_000 }],
              flows: [{ type: "topup", currency: "CDF", count: 1, total_centimes: 750_000 }],
              transfers_reversed: 0, ledger_problems: [],
            },
          },
        };
      }
      return { body: { data: [transfer], meta: { total: 1 } } };
    });

    view = await render(await WalletPage({ searchParams: Promise.resolve({}) }));
    const text = view.text();

    assert.match(text, /Customer money held/);
    assert.match(text, /2 customers with money/);
    assert.match(text, /Top-ups/);
    assert.match(text, /Received from payment providers/);
    assert.match(text, /Alice M\./);
    assert.ok(view.get(`input[name="transfer"][value="${transfer.id}"]`));
    assert.doesNotMatch(text, /do not add up/);
  });

  it("shows a customer's lines and the correction form", async () => {
    apiAnswers(() => ({
      body: {
        data: {
          customer: { id: "22222222-2222-2222-2222-222222222222", name: "Alice Mbuyi" },
          balance_centimes: 750_000, currency: "CDF",
          entries: { data: [{ id: "t-1", kind: "adjustment", amount_centimes: 700_000, balance_after_centimes: 750_000, currency: "CDF", order: null, transfer: null, reason: "Refund for a lost order", method: null, created_at: "2026-12-16T09:00:00Z" }], total: 1 },
          transfers: [transfer],
        },
      },
    }));

    view = await render(await CustomerWalletPage({ params: Promise.resolve({ customer: "22222222-2222-2222-2222-222222222222" }) }));
    const text = view.text();

    assert.match(text, /Correction by TastyLife/);
    assert.match(text, /Refund for a lost order/);
    assert.ok(view.get('select[name="direction"]'));
    assert.match(text, /Bob K\./);
  });
});

describe("the wallet actions", () => {
  it("sends switches and limits, amounts turned into centimes", async () => {
    apiAnswers(() => ({ body: { data: { settings, licence_notice: "x", money_held: false } } }));

    const result = await actions.saveWalletSettings(null, form({ enabled: "on", "transfer.max_centimes": "150000", "transfer.daily_count": "4", max_balance_centimes: "" }));

    assert.equal(result.ok, true);
    assert.equal(last()?.method, "PUT");
    assert.equal(last()?.path, "/admin/wallet/settings");
    const body = last()?.body as Record<string, unknown>;
    assert.equal(body.enabled, true);
    assert.equal(body.transfers_enabled, false);
    assert.deepEqual(body.transfer, { max_centimes: 15_000_000, daily_count: 4 });
    assert.equal("max_balance_centimes" in body, false);
  });

  it("sends a correction signed by its direction, with a key so a double click gives once", async () => {
    apiAnswers(() => ({ status: 201, body: { data: { transaction_id: "t", balance_centimes: 0 } } }));

    const customer = "22222222-2222-2222-2222-222222222222";
    const result = await actions.adjustWallet(null, form({ customer, direction: "debit", amount: "1 500", reason: "Taken back", form_id: "f-1" }));

    assert.equal(result.ok, true);
    assert.equal(last()?.path, `/admin/wallet/customers/${customer}/adjustments`);
    assert.deepEqual(last()?.body, { amount_centimes: -150_000, reason: "Taken back" });
    assert.ok(last()?.headers["Idempotency-Key"]);

    assert.equal((await actions.adjustWallet(null, form({ customer, amount: "0", reason: "Nothing here" }))).ok, false);
    assert.equal((await actions.reverseTransfer(null, form({ transfer: transfer.id, reason: "no" }))).ok, false);
  });
});

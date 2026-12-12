/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";
import { trustAnswer } from "./support/trust.ts";

/**
 * Trust and safety on the risk page (enterprise gaps B4): the rules editor,
 * what the rules did, blocking a phone or number from a flag, and lifting it.
 */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let RiskPage: Page<{ searchParams: Promise<{ status?: string }> }>;
let actions: typeof import("../src/lib/trust-safety-actions.ts");
let types: typeof import("../src/lib/trust-safety-types.ts");

before(async () => {
  RiskPage = (await import("../src/app/(console)/risk/page.tsx")).default as unknown as typeof RiskPage;
  actions = await import("../src/lib/trust-safety-actions.ts");
  types = await import("../src/lib/trust-safety-types.ts");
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
  hold_before_dispatch: false,
  failed_handover: { enabled: true, count: 5, window_hours: 24 },
  cancellations: { enabled: true, count: 3, window_days: 7 },
  new_account_cash: { enabled: true, account_age_days: 7, order_total_centimes: 5000000 },
  shared_device: { enabled: true, accounts: 3 },
};

describe("the risk page with trust and safety (B4)", () => {
  it("shows a velocity flag with block choices, what the rules did, the blocks and the rules editor", async () => {
    apiAnswers((call) => {
      if (call.path.startsWith("/admin/risk/flags")) {
        return {
          body: {
            data: [
              {
                id: "f-9", rule: "velocity", subject_type: "customer", status: "open",
                details: { action: "hold", install_id: "abcdef123456", rules: [{ rule: "velocity.orders.device", action: "hold", count: 6, max: 6, window_minutes: 60 }] },
                customer: { id: "c-1", name: "Grace", phone: "••••0001", joined_at: null }, driver: null,
                order: null, resolution_note: null, resolved_by: null, resolved_at: null, raised_at: null, updated_at: null,
              },
            ],
            meta: { total: 1 },
          },
        };
      }
      if (call.path.startsWith("/admin/risk/settings")) return { body: { data: settings } };
      if (call.path.startsWith("/admin/risk/decisions")) {
        return {
          body: {
            data: [
              { id: "d-1", checkpoint: "checkout", rule: "velocity.orders.device", action: "step_up", outcome: "passed",
                details: { count: 6, max: 6, window_minutes: 60, device: "abcdef…" }, at: "2026-12-12T09:00:00Z" },
            ],
            meta: { total: 1 },
          },
        };
      }
      if (call.path.startsWith("/admin/risk/blocks")) {
        return {
          body: {
            data: [
              { id: "b-1", type: "phone", label: "••••0042", reason: "Serial first orders", created_at: null, expires_at: null, lifted_at: null, live: true },
            ],
          },
        };
      }
      return trustAnswer(call.path);
    });

    view = await render(await RiskPage({ searchParams: Promise.resolve({}) }));
    const text = view.text();

    assert.match(text, /Too many, too fast/);
    assert.match(text, /Hold the order for review · Orders \(phone\): 6 of at most 6 in 60 minutes/);
    // Both the phone and the customer's number can be blocked from this flag.
    assert.ok(view.get('select[name="type"] option[value="device"]'));
    assert.ok(view.get('select[name="type"] option[value="phone"]'));
    // What the rules did.
    assert.match(text, /Ask for a code sent to the phone/);
    assert.match(text, /code given/);
    // Blocks.
    assert.match(text, /••••0042/);
    assert.match(text, /Until lifted/);
    // The editor: sign-ups cannot be held, only allowed or refused.
    const signupActions = [...view.container.querySelectorAll('select[name="velocity.signups.device.action"] option')].map((o) => o.getAttribute("value"));
    assert.deepEqual(signupActions, ["allow", "block"]);
    assert.equal(view.container.querySelectorAll('select[name="velocity.orders.device.action"] option').length, 4);
    assert.match(text, /No keys are set yet/);
  });
});

describe("trust and safety actions (B4)", () => {
  it("sends the rules typed, leaving out boxes left empty", async () => {
    apiAnswers(() => ({ body: { data: {} } }));

    const result = await actions.saveTrustRules(null, form({
      "velocity.orders.device.enabled": "on", "velocity.orders.device.max": "4", "velocity.orders.device.window_minutes": "30",
      "velocity.orders.device.action": "block", "velocity.signups.ip.max": "", "velocity.signups.ip.action": "nonsense",
      "promo_limits.referral.enabled": "on", "promo_limits.referral.accounts_per_device": "2",
      "app_integrity.failed_action": "hold", "mock_location.count": "5",
    }));

    assert.equal(result.ok, true);
    assert.equal(last()?.method, "PUT");
    assert.equal(last()?.path, "/admin/risk/rules");
    const body = last()?.body as {
      velocity: Record<string, Record<string, unknown>>;
      promo_limits: Record<string, Record<string, unknown>>;
      app_integrity: Record<string, unknown>;
      mock_location: Record<string, unknown>;
    };
    assert.deepEqual(body.velocity.orders.device, { enabled: true, max: 4, window_minutes: 30, action: "block" });
    assert.deepEqual(body.velocity.signups.ip, { enabled: false });
    assert.equal(body.promo_limits.referral.accounts_per_device, 2);
    assert.equal(body.app_integrity.failed_action, "hold");
    assert.equal(body.mock_location.count, 5);
  });

  it("blocks from a flag with a reason, and says why the API refused", async () => {
    apiAnswers(() => ({ status: 201, body: { data: {} } }));
    const ok = await actions.blockFromFlag(null, form({ flag: "f-9", type: "device", reason: "Same phone, five accounts", days: "7" }));
    assert.equal(ok.ok, true);
    assert.equal(last()?.path, "/admin/risk/flags/f-9/block");
    assert.deepEqual(last()?.body, { type: "device", reason: "Same phone, five accounts", days: 7 });
    assert.match(String(last()?.headers["Idempotency-Key"] ?? last()?.headers["idempotency-key"]), /^[0-9a-f]{64}$/);

    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Please check the highlighted fields.", { type: ["This flag does not name a phone."] }));
    const refused = await actions.blockFromFlag(null, form({ flag: "f-9", type: "device", reason: "x" }));
    assert.equal(refused.ok, false);
    assert.match(refused.message, /does not name a phone/);
  });

  it("lifts a block", async () => {
    apiAnswers(() => ({ body: { data: {} } }));
    const result = await actions.liftBlock(null, form({ block: "b-1" }));
    assert.equal(result.ok, true);
    assert.equal(last()?.path, "/admin/risk/blocks/b-1/lift");
  });

  it("names decision rules for translation", () => {
    assert.deepEqual(types.decisionRuleParts("velocity.orders.device"), { kind: "velocity.orders", scope: "device" });
    assert.deepEqual(types.decisionRuleParts("app_integrity.failed"), { kind: "app_integrity.failed", scope: null });
  });
});

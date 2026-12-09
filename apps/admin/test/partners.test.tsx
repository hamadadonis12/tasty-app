/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, settle, submit, type Rendered } from "./support/dom.tsx";

/** Partner apps, API keys and webhooks (tracker G-126). */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let PartnersPage: Page<Record<string, never>>;
let actions: typeof import("../src/lib/partner-actions.ts");
let DecisionForm: typeof import("../src/components/decision-form.tsx").DecisionForm;

before(async () => {
  PartnersPage = (await import("../src/app/(console)/partners/page.tsx")).default as unknown as Page<Record<string, never>>;
  actions = await import("../src/lib/partner-actions.ts");
  DecisionForm = (await import("../src/components/decision-form.tsx")).DecisionForm;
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

function form(fields: Record<string, string | string[]>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) {
    for (const one of Array.isArray(value) ? value : [value]) data.append(key, one);
  }
  return data;
}

const last = () => apiCalls[apiCalls.length - 1];

describe("partners (G-126)", () => {
  it("lists apps with their keys and webhooks, and never a key itself", async () => {
    apiAnswers((call) => ({
      body: call.path.startsWith("/admin/restaurants")
        ? { data: [{ id: "r-1", name: "Burger Lab" }], meta: { page: 1, per_page: 100, total: 1 } }
        : {
            data: {
              apps: [{
                id: "a-1", name: "Kitchen POS", description: null, scopes: ["orders:read"], platform_wide: false, active: true,
                restaurants: [{ id: "r-1", name: "Burger Lab" }],
                keys: [{ id: "k-1", name: "Production", prefix: "tlp_abc123def456", last_four: "WXYZ", active: true, last_used_at: null, expires_at: null, revoked_at: null, created_at: null }],
                webhooks: [{ id: "w-1", url: "https://pos.example/hooks", event_types: ["order.placed"], active: false, consecutive_failures: 20, disabled_at: "2026-12-08T10:00:00Z", disabled_reason: "Switched off after 20 failed tries in a row.", last_success_at: null, last_failure_at: null }],
                created_at: null,
              }],
              scopes: ["orders:read", "menu:read"],
              event_types: ["order.placed", "order.status_changed"],
              webhooks_enabled: false,
            },
          },
    }));

    view = await render(await PartnersPage({}));

    assert.match(view.text(), /Kitchen POS/);
    assert.match(view.text(), /tlp_abc123def456_…WXYZ/);
    assert.match(view.text(), /Switched off after 20 failed tries/);
    assert.match(view.text(), /Webhooks are switched off on this server/);
  });

  it("shows a new key once, in the answer", async () => {
    apiAnswers(() => ({ status: 201, body: { data: { id: "k-2", key: "tlp_abc123def456_secretsecretsecretsecret" } } }));

    const result = await actions.issuePartnerKey(null, form({ app: "a-1", name: "Production" }));

    assert.equal(last()?.path, "/admin/partners/a-1/keys");
    // A double click makes one key (review of PR #48).
    assert.ok(last()?.headers["Idempotency-Key"] || last()?.headers["idempotency-key"]);
    assert.equal(result.ok, true);
    assert.match(result.message, /tlp_abc123def456_secretsecretsecretsecret/);
    assert.match(result.message, /will not be shown again/);
  });

  it("says a repeated click's key was shown the first time, rather than showing nothing", async () => {
    apiAnswers(() => ({ status: 201, body: { data: { id: "k-2" } } }));

    const result = await actions.issuePartnerKey(null, form({ app: "a-1", name: "Production" }));

    assert.equal(result.ok, true);
    assert.match(result.message, /first click/);
    assert.doesNotMatch(result.message, /undefined/);
  });

  it("creates an app with its scopes and restaurants, and asks for a scope first", async () => {
    apiAnswers(() => ({ status: 201, body: { data: {} } }));

    const refused = await actions.savePartnerApp(null, form({ id: "", name: "POS" }));
    assert.equal(refused.ok, false);
    assert.equal(apiCalls.length, 0);

    const result = await actions.savePartnerApp(null, form({ id: "", name: "POS", scopes: ["orders:read", "menu:read"], restaurant_ids: ["r-1"] }));

    assert.equal(result.ok, true);
    assert.equal(last()?.method, "POST");
    assert.deepEqual(last()?.body, {
      name: "POS", description: null, scopes: ["orders:read", "menu:read"], platform_wide: false, restaurant_ids: ["r-1"], active: true,
    });
    assert.ok(last()?.headers["Idempotency-Key"] || last()?.headers["idempotency-key"]);
    assert.ok(revalidated.includes("/partners"));
  });

  it("adds a webhook and shows its signing secret once", async () => {
    apiAnswers(() => ({ status: 201, body: { data: { id: "w-2", secret: "whsec_abc" } } }));

    const result = await actions.addPartnerWebhook(null, form({ app: "a-1", url: "https://pos.example/hooks", event_types: ["order.placed"] }));

    assert.deepEqual(last()?.body, { url: "https://pos.example/hooks", event_types: ["order.placed"] });
    assert.match(result.message, /whsec_abc/);
  });

  it("review of PR #60: a second rotation or resend on purpose is a new request; a repeated click is not", async () => {
    apiAnswers(() => ({ body: { data: { id: "w-1", secret: "whsec_new" } } }));
    const key = () => last()?.headers["Idempotency-Key"] ?? last()?.headers["idempotency-key"];
    const rotate = (formId?: string) =>
      actions.changePartnerWebhook(null, form({ app: "a-1", endpoint: "w-1", action: "rotate", ...(formId ? { form_id: formId } : {}) }));
    const resend = (formId: string) => actions.redeliverWebhook(null, form({ app: "a-1", endpoint: "w-1", delivery: "d-1", form_id: formId }));

    // Within the same two minutes, two deliberate actions: two keys (they used to share one).
    await rotate("6b0f5d0e-1d1c-4c55-9f3e-3c1d2f7e8a01");
    const first = key();
    await rotate("0a7e3f52-90a4-4f0e-8b61-5d2b8c4e7f12");
    assert.ok(first);
    assert.notEqual(key(), first);

    // The same action sent twice (a double click): one key, so the API acts once.
    await rotate("0a7e3f52-90a4-4f0e-8b61-5d2b8c4e7f12");
    const again = key();
    await rotate("0a7e3f52-90a4-4f0e-8b61-5d2b8c4e7f12");
    assert.equal(key(), again);

    // Without an id, each call is its own request.
    await rotate();
    const bare = key();
    await rotate();
    assert.notEqual(key(), bare);

    await resend("1f2e3d4c-5b6a-4789-8abc-def012345678");
    const resent = key();
    await resend("2f2e3d4c-5b6a-4789-8abc-def012345678");
    assert.notEqual(key(), resent);
  });

  it("review of PR #60: the form keeps its action id for a repeated click and draws a new one after a success", async () => {
    const sent: string[] = [];
    let answer = { ok: true, message: "Done." };
    let release = () => {};
    let hold: Promise<void> | null = new Promise<void>((resolve) => (release = resolve));
    const record = async (_state: unknown, data: FormData) => {
      sent.push(String(data.get("form_id")));
      await hold;
      return answer;
    };
    view = await render(<DecisionForm action={record} label="Rotate" />);

    // A second click while the first is still on its way: the same id.
    await submit(view.get("form"));
    await submit(view.get("form"));
    hold = null;
    release();
    await settle();
    await settle();
    assert.equal(sent.length, 2);
    assert.match(sent[0] ?? "", /^[0-9a-f-]{36}$/);
    assert.equal(sent[1], sent[0]);

    // After it worked, the next click is a new action.
    await submit(view.get("form"));
    await settle();
    assert.notEqual(sent[2], sent[0]);

    // After a failure, trying again is the same action.
    answer = { ok: false, message: "No." };
    await submit(view.get("form"));
    await settle();
    await submit(view.get("form"));
    await settle();
    assert.notEqual(sent[3], sent[2]);
    assert.equal(sent[4], sent[3]);
  });
});

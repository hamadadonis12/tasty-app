/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** Partner apps, API keys and webhooks (tracker G-126). */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let PartnersPage: Page<Record<string, never>>;
let actions: typeof import("../src/lib/partner-actions.ts");

before(async () => {
  PartnersPage = (await import("../src/app/(console)/partners/page.tsx")).default as unknown as Page<Record<string, never>>;
  actions = await import("../src/lib/partner-actions.ts");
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
});

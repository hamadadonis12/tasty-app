/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext, revalidated } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";

/** POS integrations in the admin console (docs/integrations/pos-api.md). */
type Page<P> = (props: P) => Promise<React.ReactElement>;

let IntegrationsPage: Page<Record<string, never>>;
let ConnectionPage: Page<{ params: Promise<{ connection: string }> }>;
let actions: typeof import("../src/lib/integration-actions.ts");

before(async () => {
  IntegrationsPage = (await import("../src/app/(console)/integrations/page.tsx")).default as unknown as Page<Record<string, never>>;
  ConnectionPage = (await import("../src/app/(console)/integrations/[connection]/page.tsx")).default as unknown as Page<{ params: Promise<{ connection: string }> }>;
  actions = await import("../src/lib/integration-actions.ts");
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

const health = { succeeded: 9, failed: 0, dead: 1, pending: 0, failure_rate: 0.1, last_success_at: null, last_failure_at: null, address_switched_off: true, disabled_reason: "Switched off after 20 failed tries in a row." };

const connection = {
  id: "c-1", location_id: "c-1", environment: "sandbox", status: "active", auto_accept: false, external_location_id: null,
  provider: { id: "p-1", name: "Kitchen POS", active: true }, branch: { id: "b-1", name: "Gombe", restaurant: "Burger Lab" },
  store_status: "open", enabled_at: null, disabled_at: null, disabled_reason: null, created_at: null,
  webhook: { url: "https://till.example/hooks", event_types: ["order.created"], active: false, disabled_reason: null },
  keys: [], health,
  deliveries: [{ id: "d-1", event_id: "e-1", event_type: "order.created", status: "dead", attempts: 10, response_code: 500, error: "HTTP 500", duration_ms: 12, next_attempt_at: null, delivered_at: null, created_at: "2026-12-12T10:00:00Z" }],
  menu_imports: [{ id: "m-1", status: "succeeded", dry_run: true, summary: { "items.create": 3, applied: false }, errors: null, created_at: "2026-12-12T09:00:00Z" }],
};

describe("POS integrations", () => {
  it("lists providers with their failure rate and connected branches with their health", async () => {
    apiAnswers(() => ({
      body: { data: {
        providers: [{ id: "p-1", name: "Kitchen POS", active: true, connections: 1, failure_rate: 0.1 }],
        connections: [connection],
        event_types: ["order.created"],
        branches: [{ id: "b-1", name: "Gombe", restaurant: "Burger Lab" }],
        webhooks_enabled: false,
      } },
    }));

    view = await render(await IntegrationsPage({}));

    assert.match(view.text(), /Kitchen POS/);
    assert.match(view.text(), /10 %/);
    assert.match(view.text(), /Burger Lab · Gombe/);
    assert.match(view.text(), /POS address switched off/);
    assert.match(view.text(), /Create sandbox credentials/);
    assert.match(view.text(), /Webhooks are switched off on this server/);
  });

  it("shows a connection with its log, menu pushes and the sandbox's Simulate order", async () => {
    apiAnswers(() => ({ body: { data: { ...connection, event_types: ["order.created", "order.updated"] } } }));

    view = await render(await ConnectionPage({ params: Promise.resolve({ connection: "c-1" }) }));

    assert.match(view.text(), /Simulate order/);
    assert.match(view.text(), /HTTP 500/);
    assert.match(view.text(), /items.create: 3/);
    assert.match(view.text(), /Switched off after 20 failed tries/);
  });

  it("shows the till under the restaurant's head: branches, address, key, figures and the failed log", async () => {
    const restaurant = { id: "r-1", name: "Burger Lab", status: "active", status_reason: null, is_orderable: true, branches: [], members: [], setup: null };
    apiAnswers((call) => {
      if (call.path.startsWith("/auth/me")) return { body: { data: { user: { name: "Grace", role: "tastylife_admin", permissions: ["admin.partner.manage"] } } } };
      if (call.path === "/admin/restaurants/r-1") return { body: { data: restaurant } };
      if (call.path.endsWith("/overview")) return { status: 500, body: { error: { message: "no" } } };
      return { body: { data: {
        ...connection,
        environment: "production",
        branch: { ...connection.branch, restaurant_id: "r-1" },
        siblings: [{ id: "c-1", branch: "Gombe" }, { id: "c-2", branch: "Limete" }],
        keys: [{ id: "k-1", name: "Till", prefix: "tl_live_", last_four: "9c1e", active: true, last_used_at: null }],
        health: { ...health, succeeded: 98, dead: 2, address_switched_off: false, last_success_at: "2026-12-26T10:00:00Z", average_ms: 214, retried_ok: 1 },
        deliveries: [
          { ...connection.deliveries[0], order_reference: "TL-8790", duration_ms: 1200 },
          { id: "d-2", event_id: "e-2", event_type: "order.updated", order_reference: "TL-8812", status: "succeeded", attempts: 1, response_code: 200, error: null, duration_ms: 190, next_attempt_at: null, delivered_at: "2026-12-26T16:33:00Z", created_at: "2026-12-26T16:33:00Z" },
        ],
        max_attempts: 10,
        event_types: ["order.created", "order.updated"],
      } } };
    });

    view = await render(await ConnectionPage({ params: Promise.resolve({ connection: "c-1" }), searchParams: Promise.resolve({}) } as never));
    const text = view.text();

    assert.match(text, /Burger Lab/);
    assert.match(text, /Till \(POS\) connection, Gombe branch/);
    assert.ok(view.get('a[href="/integrations/c-2"]'), "the other branch's till");
    assert.match(text, /Reachable/);
    assert.match(text, /tl_live_••••••••9c1e/);
    assert.match(text, /98%/);
    assert.match(text, /1 retry worked/);
    assert.match(text, /214 ms/);
    assert.match(text, /TL-8790/);
    assert.match(text, /1\.2 s/);
    assert.match(text, /Failed 1/);
    assert.match(text, /tried again up to 10 times/);
    assert.ok(view.get('a[href="/restaurants/r-1"]'), "back to the restaurant");
    assert.ok(view.get('input[type="checkbox"][form="webhook-form"][value="order.created"]'));
    assert.ok(view.get('input[name="action"][value="revoke_key"]'), "a key can be stopped");
    assert.ok(view.get('input[name="action"][value="rotate_secret"]'), "the secret can be renewed");
  });

  it("connects a branch, and asks for a provider and a branch first", async () => {
    apiAnswers(() => ({ status: 201, body: { data: {} } }));

    const refused = await actions.createConnection(null, form({ provider_id: "", branch_id: "" }));
    assert.equal(refused.ok, false);
    assert.equal(apiCalls.length, 0);

    const result = await actions.createConnection(null, form({ provider_id: "p-1", branch_id: "b-1", environment: "sandbox" }));
    assert.equal(result.ok, true);
    assert.deepEqual(last()?.body, { provider_id: "p-1", branch_id: "b-1", environment: "sandbox" });
    assert.ok(revalidated.includes("/integrations"));
  });

  it("simulates an order and sends a delivery again", async () => {
    apiAnswers(() => ({ status: 201, body: { data: {} } }));

    await actions.changeConnection(null, form({ connection: "c-1", action: "simulate", fulfilment: "pickup" }));
    assert.equal(last()?.path, "/admin/integrations/connections/c-1/simulate-order");
    assert.deepEqual(last()?.body, { fulfilment: "pickup" });

    await actions.changeConnection(null, form({ connection: "c-1", action: "resend", delivery: "d-1" }));
    assert.equal(last()?.path, "/admin/integrations/connections/c-1/deliveries/d-1/resend");
  });

  it("returns sandbox credentials once, with the Postman environment", async () => {
    apiAnswers(() => ({ status: 201, body: { data: {
      location_id: "loc-1", api_key: "tlp_abc_secret", webhook_secret: "whsec_x", base_url: "http://localhost:8000/api/v1",
      postman_environment: { name: "TastyLife POS Sandbox", values: [] },
    } } }));

    const result = await actions.issueSandboxCredentials("p-1", "", "");

    assert.equal(result.ok, true);
    assert.equal(result.credentials?.api_key, "tlp_abc_secret");
    assert.deepEqual(last()?.body, { provider_id: "p-1", branch_id: null, webhook_url: null });
    assert.ok(last()?.headers["Idempotency-Key"] || last()?.headers["idempotency-key"]);
  });
});

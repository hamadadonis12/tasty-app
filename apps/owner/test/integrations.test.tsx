/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it, mock } from "node:test";

import { click, render, settle, type Rendered } from "./support/dom.tsx";
import { ordersToRing, type PosAttention, type PosIntegration } from "../src/lib/integration-types.ts";

/**
 * The Integrations page (docs/integrations/pos-api.md) and the kitchen
 * screen's fallback when a POS is connected. The server actions are stood in
 * for.
 */
type Result = { ok: boolean; message: string | null; shown?: string | null };

const calls: { name: string; args: unknown[] }[] = [];
let nextResult: Result = { ok: true, message: null };

mock.module(new URL("../src/lib/integration-actions.ts", import.meta.url).href, {
  namedExports: Object.fromEntries(
    [
      "enableIntegration",
      "disableIntegration",
      "setAutoAccept",
      "issueIntegrationKey",
      "rotateIntegrationKey",
      "revokeIntegrationKey",
      "saveIntegrationWebhook",
      "rotateIntegrationSecret",
      "testIntegration",
      "resendIntegrationDelivery",
      "integrationAttention",
    ].map((name) => [
      name,
      async (...args: unknown[]): Promise<Result> => {
        calls.push({ name, args });
        return nextResult;
      },
    ]),
  ),
});

let panel: typeof import("../src/components/integration-panel.tsx");

before(async () => {
  panel = await import("../src/components/integration-panel.tsx");
});

let view: Rendered | null = null;

beforeEach(() => {
  calls.length = 0;
  nextResult = { ok: true, message: null };
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const health = { succeeded: 4, failed: 1, dead: 0, pending: 2, failure_rate: 0, last_success_at: null, last_failure_at: null, address_switched_off: false, disabled_reason: null };

function data(status: "pending" | "active", withWebhook = true): PosIntegration {
  return {
    event_types: ["order.created", "order.updated", "order.cancelled"],
    webhooks_enabled: true,
    docs_url: "https://example.test/pos-api.md",
    connection: {
      id: "loc-1",
      location_id: "loc-1",
      environment: "production",
      status,
      auto_accept: false,
      provider: { id: "p-1", name: "Kitchen POS", active: true },
      branch: { id: "b-1", name: "Gombe", restaurant: "Burger Lab" },
      store_status: "open",
      enabled_at: null,
      disabled_reason: null,
      webhook: withWebhook ? { url: "https://till.example/hooks", event_types: ["order.created"], active: true, disabled_reason: null } : null,
      keys: [{ id: "k-1", name: "Till", prefix: "abcdefabcdef", last_four: "WXYZ", active: true, last_used_at: null, expires_at: null, revoked_at: null }],
      health,
      deliveries: [
        { id: "d-1", event_id: "e-1", event_type: "order.created", status: "dead", attempts: 10, response_code: 500, error: "HTTP 500", duration_ms: 30, next_attempt_at: null, delivered_at: null, created_at: "2026-12-12T10:00:00Z" },
      ],
    },
  };
}

describe("the Integrations page", () => {
  it("shows the location id and lets the restaurant switch the connection on", async () => {
    view = await render(<panel.IntegrationPanel branchId="b-1" data={data("pending")} locale="en" />);

    assert.match(view.text(), /loc-1/);
    assert.match(view.text(), /Waiting for you to switch it on/);
    await click(view.byText("Switch on", "button"));
    await settle();

    assert.deepEqual(calls[0], { name: "enableIntegration", args: ["b-1", false] });
  });

  it("shows a new key once, with a copy button", async () => {
    view = await render(<panel.IntegrationPanel branchId="b-1" data={data("active")} locale="en" />);
    nextResult = { ok: true, message: null, shown: "tlp_abcdefabcdef_secretsecret" };

    await click(view.byText("Make a key", "button"));
    await settle();

    assert.equal(calls[0]?.name, "issueIntegrationKey");
    assert.match(view.text(), /copy it now, it will not be shown again/);
    assert.match(view.text(), /tlp_abcdefabcdef_secretsecret/);

    await click(view.byText("I have saved it", "button"));
    assert.doesNotMatch(view.text(), /tlp_abcdefabcdef_secretsecret/);
  });

  it("sends a test, and sends a failed message again from the log", async () => {
    view = await render(<panel.IntegrationPanel branchId="b-1" data={data("active")} locale="en" />);

    assert.match(view.text(), /Gave up/);
    await click(view.byText("Send a test", "button"));
    await settle();
    await click(view.byText("Send again", "button"));
    await settle();

    assert.deepEqual(calls.map((c) => c.name), ["testIntegration", "resendIntegrationDelivery"]);
    assert.deepEqual(calls[1]?.args, ["b-1", "d-1"]);
  });

  it("saves the webhook address with the chosen events", async () => {
    view = await render(<panel.IntegrationPanel branchId="b-1" data={data("active")} locale="en" />);
    nextResult = { ok: true, message: null, shown: "whsec_new" };

    await click(view.byText("Save", "button"));
    await settle();

    assert.deepEqual(calls[0], { name: "saveIntegrationWebhook", args: ["b-1", "https://till.example/hooks", ["order.created"]] });
    assert.match(view.text(), /whsec_new/);
  });

  it("shows an error from the API", async () => {
    view = await render(<panel.IntegrationPanel branchId="b-1" data={data("active")} locale="fr" />, "fr");
    nextResult = { ok: false, message: "Adresse refusée" };

    await click(view.byText("Envoyer un test", "button"));
    await settle();

    assert.match(view.text(), /Adresse refusée/);
  });
});

describe("the kitchen fallback with a POS", () => {
  const orders = [{ id: "o-1" }, { id: "o-2" }];
  const attention = (over: Partial<PosAttention>): PosAttention => ({
    connected: true, provider: "Kitchen POS", status: "active", auto_accept: true, healthy: true, problem: null, orders: [], ...over,
  });

  it("rings for every order without a POS, or when it cannot tell", () => {
    assert.deepEqual(ordersToRing(orders, null), orders);
    assert.deepEqual(ordersToRing(orders, attention({ connected: false })), orders);
  });

  it("rings only for the orders the POS did not take", () => {
    assert.deepEqual(ordersToRing(orders, attention({})), []);
    assert.deepEqual(ordersToRing(orders, attention({ orders: [{ id: "o-2", reason: "not_delivered" }] })), [{ id: "o-2" }]);
  });
});

/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, cookieJar, resetNext } from "./support/next.ts";
import { render, type Rendered } from "./support/dom.tsx";
import { translatorFor } from "../src/lib/i18n/translate.ts";

/**
 * An order's chat on the console (package "After ordering";
 * docs/ops/order-chat.md): read on purpose with a reason, which the API
 * records; first names only, hidden numbers marked.
 */
let ChatLog: typeof import("../src/components/chat-log.tsx").ChatLog;

before(async () => {
  ({ ChatLog } = await import("../src/components/chat-log.tsx"));
});

let view: Rendered | null = null;

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_admin_session", { value: "tok-1" });
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const ORDER = "11111111-2222-3333-4444-555555555555";

describe("an order's chat", () => {
  it("sends the reason, lists who wrote what, and marks hidden numbers", async () => {
    apiAnswers(() => ({
      body: {
        data: {
          messages: [
            { id: 1, from: "customer", sender_name: "Jérôme", text: "Call me on •••", quick_reply: null, masked: true, sent_at: "2026-12-12T17:00:00+00:00", read_at: "2026-12-12T17:01:00+00:00" },
            { id: 2, from: "driver", sender_name: "Patrick", text: "I'm outside", quick_reply: "outside", masked: false, sent_at: "2026-12-12T17:02:00+00:00", read_at: null },
          ],
          restaurant_messages: [
            { id: 7, thread: "driver", from: "restaurant", sender_name: "Burger Lab", text: "Ready in 5", quick_reply: null, masked: false, sent_at: "2026-12-12T16:50:00+00:00", read_at: null },
            { id: 8, thread: "customer", from: "restaurant", sender_name: "Burger Lab", text: "Chips instead of fries?", quick_reply: null, masked: false, sent_at: "2026-12-12T16:40:00+00:00", read_at: null },
          ],
          retention_days: 30,
        },
      },
    }));

    view = await render(await ChatLog({ orderId: ORDER, reason: "Customer complaint", t: translatorFor("en"), locale: "en" }));
    const text = view.container.textContent ?? "";

    assert.equal(apiCalls[0]?.path, `/admin/orders/${ORDER}/chat?reason=Customer%20complaint`);
    assert.match(text, /Jérôme \(customer\)/);
    assert.match(text, /Patrick \(driver\)/);
    assert.match(text, /Number hidden/);
    assert.match(text, /Not read/);
    assert.match(text, /deleted after 30 days/);
    assert.match(text, /Chat between restaurant and driverBurger Lab \(restaurant\)[^]*Ready in 5/);
    assert.match(text, /Messages from the restaurant to the customerBurger Lab \(restaurant\)[^]*Chips instead of fries\?/);
  });

  it("says when there are none, in French", async () => {
    apiAnswers(() => ({ body: { data: { messages: [], retention_days: 30 } } }));
    view = await render(await ChatLog({ orderId: ORDER, reason: "x", t: translatorFor("fr"), locale: "fr" }));
    assert.match(view.container.textContent ?? "", /Aucun message/);
  });
});

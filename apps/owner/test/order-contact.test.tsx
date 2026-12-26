/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it, mock } from "node:test";

import { click, render, settle, type, type Rendered } from "./support/dom.tsx";

/** The restaurant's messages with the driver and the customer (owner request, Dec 2026). */

const sent: unknown[][] = [];
const messages: { id: number; from: string; mine: boolean; text: string; quick_reply: null; masked: boolean; client_id: null; sent_at: string; read_at: null }[] = [];

const view = (thread: "driver" | "customer") => ({
  thread,
  open: true,
  closed_because: null,
  can_write: true,
  other: { role: thread, first_name: thread === "driver" ? "Sylvie" : "Marie" },
  unread: 0,
  quick_replies: [{ code: "ready_in_10", text: "Ready in 10 minutes" }],
  messages: [...messages],
  privacy_note: "Phone numbers and email addresses are hidden in messages.",
  unread_by_thread: { driver: 2, customer: 0 },
});

mock.module(new URL("../src/lib/contact-actions.ts", import.meta.url).href, {
  namedExports: {
    readChat: async (_order: string, thread: "driver" | "customer") => ({ ok: true, data: view(thread) }),
    sendChat: async (...args: unknown[]) => {
      sent.push(args);
      messages.push({ id: messages.length + 1, from: "restaurant", mine: true, text: String(args[2] ?? "Ready in 10 minutes"), quick_reply: null, masked: false, client_id: null, sent_at: new Date().toISOString(), read_at: null });
      return { ok: true, data: messages[messages.length - 1] };
    },
    markChatRead: async () => undefined,
    startCall: async () => ({ ok: false, message: "test" }),
    currentCall: async () => null,
    callAction: async () => ({ ok: false, message: "test" }),
    sendSignals: async () => true,
    readSignals: async () => ({ ok: false, message: "test" }),
  },
});

let contact: typeof import("../src/components/order-contact.tsx");
let calls: typeof import("../src/components/call-provider.tsx");

before(async () => {
  contact = await import("../src/components/order-contact.tsx");
  calls = await import("../src/components/call-provider.tsx");
});

let rendered: Rendered | null = null;

beforeEach(() => {
  sent.length = 0;
  messages.length = 0;
});

afterEach(async () => {
  await rendered?.unmount();
  rendered = null;
});

const page = () => (
  <calls.CallProvider>
    <contact.OrderContact orderId="11111111-1111-1111-1111-111111111111" reference="TL-ABC" hasDriver driverName="Sylvie M." customerName="Marie K.">
      <contact.MessageButton thread="driver" className="">Message driver</contact.MessageButton>
      <contact.MessageButton thread="customer" className="">Message customer</contact.MessageButton>
    </contact.OrderContact>
  </calls.CallProvider>
);

describe("the order page's messages", () => {
  it("shows the driver's unread count, opens on the driver and sends a message", async () => {
    rendered = await render(page());
    await settle();
    await new Promise((r) => setTimeout(r, 20));
    await settle();
    assert.match(rendered.byText("Message driver", "button").textContent ?? "", /2/);

    await click(rendered.byText("Message driver", "button"));
    await new Promise((r) => setTimeout(r, 20));
    await settle();
    assert.ok(rendered.get('[role="dialog"]'));
    assert.match(rendered.text(), /Sylvie/);

    await type(rendered.get("#contact-text"), "The order is ready");
    await click(rendered.byText("Send", "button"));
    await settle();
    assert.equal(sent.length, 1);
    assert.deepEqual(sent[0].slice(0, 4), ["11111111-1111-1111-1111-111111111111", "driver", "The order is ready", null]);
  });

  it("writes to the customer with a quick reply", async () => {
    rendered = await render(page());
    await click(rendered.byText("Message customer", "button"));
    await new Promise((r) => setTimeout(r, 20));
    await settle();
    assert.match(rendered.text(), /Marie/);
    await click(rendered.byText("Ready in 10 minutes", "button"));
    await settle();
    assert.deepEqual(sent[0].slice(0, 4), ["11111111-1111-1111-1111-111111111111", "customer", null, "ready_in_10"]);
  });
});

/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it } from "node:test";

import { apiAnswers, cookieJar, requestHeaders, resetNext } from "./support/next.ts";
import { click, render, settle, type Rendered } from "./support/dom.tsx";
import type { OrderDetail } from "../src/lib/types.ts";

/**
 * The printed kitchen ticket and automatic printing of accepted orders.
 */
let KitchenTicket: typeof import("../src/components/kitchen-ticket.tsx").KitchenTicket;
let printing: typeof import("../src/components/print-ticket.tsx");
let tickets: typeof import("../src/lib/ticket-printing.ts");
let OrderPage: typeof import("../src/app/(portal)/orders/[order]/page.tsx").default;
let ticketQr: typeof import("../src/lib/ticket-qr.ts");
let translatorFor: typeof import("../src/lib/i18n/translate.ts").translatorFor;

let headers: typeof import("../security-headers.ts");

before(async () => {
  headers = await import("../security-headers.ts");
  ({ KitchenTicket } = await import("../src/components/kitchen-ticket.tsx"));
  printing = await import("../src/components/print-ticket.tsx");
  tickets = await import("../src/lib/ticket-printing.ts");
  OrderPage = (await import("../src/app/(portal)/orders/[order]/page.tsx")).default;
  ({ translatorFor } = await import("../src/lib/i18n/translate.ts"));
  ticketQr = await import("../src/lib/ticket-qr.ts");
});

let view: Rendered | null = null;

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_owner_session", { value: "tok-1" });
  cookieJar.set("tastylife_lang", { value: "en" });
  window.localStorage.clear();
  document.querySelectorAll("iframe").forEach((frame) => frame.remove());
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const ORDER = "11111111-2222-3333-4444-555555555555";

function order(overrides: Partial<OrderDetail> = {}): OrderDetail {
  return {
    id: ORDER,
    reference: "TL-4821",
    status: "accepted",
    status_label: "Accepted",
    placed_at: "2026-12-08T09:05:00+00:00",
    accepted_at: "2026-12-08T09:06:00+00:00",
    ready_at: null,
    delivered_at: null,
    total_centimes: 2500000,
    currency: "CDF",
    item_count: 3,
    customer_name: "Didier M.",
    available_stages: ["preparing", "cancelled"],
    driver: null,
    restaurant_name: "Chez Mama",
    branch_name: "Gombe",
    fulfilment: "pickup",
    items: [
      {
        name: "Poulet mayo",
        quantity: 2,
        unit_price_centimes: 800000,
        line_total_centimes: 1600000,
        notes: "No onions please",
        modifiers: [{ name: "Extra pili-pili", price_delta_centimes: 50000 }],
      },
      {
        name: "Family combo",
        quantity: 1,
        unit_price_centimes: 900000,
        line_total_centimes: 900000,
        notes: null,
        modifiers: [],
        components: [
          { item_id: null, name: "Fries", quantity: 2 },
          { item_id: null, name: "Fanta", quantity: 1 },
        ],
      },
    ],
    subtotal_centimes: 2500000,
    delivery_fee_centimes: 0,
    cancellation_reason: null,
    cancellation_code: null,
    cancellation_message: null,
    delivery_area: null,
    ...overrides,
  };
}

describe("the kitchen ticket", () => {
  it("shows what the kitchen needs: number, pickup or delivery, time, dishes with options, combo contents and notes", async () => {
    view = await render(<KitchenTicket order={order()} t={translatorFor("en")} locale="en" />);
    const text = view.text();

    assert.match(text, /TL-4821/);
    assert.match(text, /Pickup at the counter/);
    assert.match(text, /Chez Mama/);
    // 09:05 UTC is 10:05 in Kinshasa.
    assert.match(text, /Ordered .*10:05/);
    assert.match(text, /2 × Poulet mayo/);
    assert.match(text, /\+ Extra pili-pili/);
    assert.match(text, /Note: No onions please/);
    assert.match(text, /– 2 × Fries/);
    assert.match(text, /– Fanta/);
    assert.match(text, /3 items/);
    // No prices on a kitchen ticket.
    assert.doesNotMatch(text, /CDF|FC|16 000/);
  });

  it("says delivery for an order a driver takes", async () => {
    view = await render(<KitchenTicket order={order({ fulfilment: "delivery" })} t={translatorFor("fr")} locale="fr" />, "fr");
    assert.match(view.text(), /Livraison/);
  });

  it("is on the order's page, hidden until printed, with a Print ticket button", async () => {
    apiAnswers(() => ({ body: { data: order() } }));
    view = await render(await OrderPage({ params: Promise.resolve({ order: ORDER }) }));

    const ticket = view.get(".kitchen-ticket");
    assert.ok(ticket.closest(".print\\:block"));
    assert.ok(view.byText("Print ticket", "button"));
  });
});

describe("the order's money and disputes (QA R3, D10, D11)", () => {
  it("shows the voucher and who paid it, refunds taken off the statement, and a note box on the open dispute", async () => {
    apiAnswers(() => ({
      body: {
        data: order({
          status: "delivered",
          fulfilment: "delivery",
          subtotal_centimes: 2565000,
          delivery_fee_centimes: 150000,
          total_centimes: 2458500,
          discount: { total_centimes: 256500, offer_centimes: 0, code_centimes: 256500, points_centimes: 0, restaurant_pays_centimes: 0, tastylife_pays_centimes: 256500 },
          refunds: [{ dispute_id: "d-1", resolution_code: "refund_customer", amount_centimes: 500000, currency: "CDF", route: "support_pays", charged_to_restaurant: true, agreed_at: null, expected_by: null }],
          disputes: [
            { id: "d-1", opened_by_party: "customer", reason_code: "missing_items", reason: "Items missing", description: "1 × Fanta", status: "resolved", resolution_code: "refund_customer", resolution_amount_minor: 500000, created_at: null },
            { id: "66666666-6666-6666-6666-666666666666", opened_by_party: "restaurant", reason_code: "customer_claim_unfair", reason: "Customer claim is unfair", description: "Handed over with the code", status: "open", resolution_code: null, resolution_amount_minor: null, created_at: null },
          ],
        }),
      },
    }));
    view = await render(await OrderPage({ params: Promise.resolve({ order: ORDER }) }));

    const discount = view.get('[data-testid="order-discount"]').textContent ?? "";
    assert.match(discount, /Discount/);
    assert.match(discount, /Paid by TastyLife/);
    assert.match(discount, /2[\s\u202f\u00a0]565/);
    assert.match(view.get('[data-testid="order-refunds"]').textContent ?? "", /Taken off your next statement/);
    assert.ok(view.get('[data-testid="order-disputes"] input[name="note"]'), "a note can be added to the open dispute");
    // With one already open, no second dispute is offered.
    assert.equal(view.container.querySelector('select[name="reason_code"]'), null);
  });
});

describe("printing accepted orders by themselves", () => {
  it("only prints orders accepted after it was switched on, and each only once", async () => {
    tickets.writeAutoPrint(true, "b-gombe", new Date("2026-12-08T09:00:00Z"));
    const before = { id: "o-old", status: "accepted", accepted_at: "2026-12-08T08:59:00Z" };
    const after = { id: "o-new", status: "preparing", accepted_at: "2026-12-08T09:01:00Z" };
    const cancelled = { id: "o-gone", status: "cancelled", accepted_at: "2026-12-08T09:02:00Z" };

    // Every frame put on the page, even one removed again at once (the
    // test browser refuses to load frames, which counts as a failed print).
    const frames: (string | null)[] = [];
    const append = document.body.appendChild.bind(document.body);
    document.body.appendChild = (<T extends Node>(node: T): T => {
      if (node instanceof HTMLIFrameElement) frames.push(node.getAttribute("src"));
      return append(node);
    }) as typeof document.body.appendChild;

    try {
      view = await render(<printing.AutoPrintTickets branchId="b-gombe" orders={[before, after, cancelled]} />);
      await settle();
      for (let i = 0; i < 50 && printing.ticketWaiting("o-new"); i++) await new Promise((r) => setTimeout(r, 20));
    } finally {
      document.body.appendChild = append;
    }

    assert.deepEqual(frames, ["/ticket/o-new"]);
    // Not recorded until the ticket has loaded and print() has run (review H1).
    assert.equal(tickets.hasPrinted("o-new"), false);
    assert.equal(tickets.hasPrinted("o-old"), false);
  });

  it("does nothing while switched off, and remembers the switch in this browser", async () => {
    view = await render(<printing.AutoPrintTickets branchId="b-gombe" orders={[{ id: "o-1", status: "accepted", accepted_at: new Date().toISOString() }]} />);
    await settle();
    assert.equal(document.querySelectorAll("iframe").length, 0);

    assert.equal(tickets.readAutoPrint(), null);
    tickets.writeAutoPrint(true, "b-gombe");
    assert.notEqual(tickets.autoPrintSince(tickets.readAutoPrint(), "b-gombe"), null);
    tickets.writeAutoPrint(false, "b-gombe");
    assert.equal(tickets.readAutoPrint(), null);
  });

  it("prints only a frame that really holds a ticket, and says whether it did", () => {
    let printed = 0;
    const frame = (hasTicket: boolean, fails = false) =>
      ({
        contentDocument: { querySelector: () => (hasTicket ? {} : null) },
        contentWindow: {
          focus: () => {},
          print: () => {
            if (fails) throw new Error("Blocked a frame from accessing a cross-origin frame.");
            printed++;
          },
        },
      }) as unknown as HTMLIFrameElement;

    assert.equal(printing.printFrame(frame(true)), true);
    assert.equal(printing.printFrame(frame(false)), false);
    assert.equal(printing.printFrame(frame(true, true)), false);
    assert.equal(printed, 1);
  });

  it("prints for the branch it was switched on for, never for another or for all branches", async () => {
    tickets.writeAutoPrint(true, "b-gombe", new Date("2026-12-08T09:00:00Z"));
    const accepted = { id: "o-limete", status: "accepted", accepted_at: "2026-12-08T09:01:00Z" };

    assert.equal(tickets.autoPrintSince(tickets.readAutoPrint(), "b-limete"), null);
    assert.equal(tickets.autoPrintSince(tickets.readAutoPrint(), null), null);
    view = await render(<printing.AutoPrintTickets branchId={null} orders={[accepted]} />);
    await settle();
    assert.equal(document.querySelectorAll("iframe").length, 0);

    // A switch saved before it knew its branch counts as off.
    window.localStorage.setItem("tastylife.autoPrintTickets", "2026-12-08T09:00:00.000Z");
    assert.equal(tickets.autoPrintSince(tickets.readAutoPrint(), "b-gombe"), null);
  });

  it("keeps the printed list short", () => {
    for (let i = 0; i < 320; i++) tickets.markPrinted(`o-${i}`);
    assert.equal(tickets.hasPrinted("o-0"), false);
    assert.equal(tickets.hasPrinted("o-319"), true);
    assert.equal(tickets.shouldAutoPrint({ status: "accepted", accepted_at: null }, "2026-12-08T09:00:00Z"), false);
  });
});

describe("the ticket's QR code, reprinting and printing on accept", () => {
  it("prints a QR code linking to the order's page in this portal, with the reference under it", async () => {
    requestHeaders.set("host", "owner.tastylife.test");
    requestHeaders.set("x-forwarded-proto", "https");
    assert.equal(await ticketQr.orderLink(ORDER), `https://owner.tastylife.test/orders/${ORDER}`);

    const svg = await ticketQr.ticketQr(ORDER);
    assert.ok(svg?.startsWith("<svg"));
    view = await render(<KitchenTicket order={order()} t={translatorFor("fr")} locale="fr" qrSvg={svg} />, "fr");
    assert.ok(view.get(".ticket-qr svg"));
    assert.match(view.text(), /Scannez pour ouvrir la commande · TL-4821/);
  });

  it("the order page's ticket carries the QR code", async () => {
    requestHeaders.set("host", "owner.tastylife.test");
    apiAnswers(() => ({ body: { data: order() } }));
    view = await render(await OrderPage({ params: Promise.resolve({ order: ORDER }) }));
    assert.ok(view.get(".kitchen-ticket .ticket-qr svg"));
  });

  it("says Reprint ticket once this browser has printed it", async () => {
    window.print = () => {};
    view = await render(<printing.PrintTicketButton orderId={ORDER} />);
    const button = view.byText("Print ticket", "button");
    await click(button);
    assert.ok(view.byText("Reprint ticket", "button"));
    assert.equal(tickets.hasPrinted(ORDER), true);
  });

  it("printOrderTicket never queues the same order twice, and skips a printed one unless asked again", async () => {
    const first = printing.printOrderTicket("o-a");
    assert.equal(printing.printOrderTicket("o-a"), first);
    assert.equal(printing.ticketWaiting("o-a"), true);

    tickets.markPrinted("o-b");
    assert.equal(await printing.printOrderTicket("o-b"), false);
    assert.equal(printing.ticketWaiting("o-b"), false);
    // Refused ids never reach a frame.
    assert.equal(await printing.printOrderTicket("../admin"), false);
  });

  it("accepting prints at once only when automatic printing is on for the order's branch", () => {
    printing.printIfAutoPrinting("o-c", "b-gombe");
    assert.equal(printing.ticketWaiting("o-c"), false);

    tickets.writeAutoPrint(true, "b-gombe");
    printing.printIfAutoPrinting("o-c", null);
    assert.equal(printing.ticketWaiting("o-c"), false);

    printing.printIfAutoPrinting("o-c", "b-gombe");
    assert.equal(printing.ticketWaiting("o-c"), true);
  });
});

describe("framing (review H1)", () => {
  it("lets only the portal itself frame the ticket page, and nobody frame anything else", () => {
    const ticket = headers.headersFor("/ticket/11111111-2222-3333-4444-555555555555");
    assert.equal(ticket["X-Frame-Options"], "SAMEORIGIN");
    assert.match(ticket["Content-Security-Policy"], /frame-ancestors 'self'/);
    assert.equal(ticket["X-Content-Type-Options"], "nosniff");

    for (const path of ["/", "/orders", "/orders/11111111-2222-3333-4444-555555555555", "/ticketing", "/login"]) {
      const other = headers.headersFor(path);
      assert.equal(other["X-Frame-Options"], "DENY", path);
      assert.match(other["Content-Security-Policy"], /frame-ancestors 'none'/, path);
    }
  });
});

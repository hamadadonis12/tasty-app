/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it, mock } from "node:test";

import { act } from "react";

import "./support/next.ts";
import { click, render, settle, type, type Rendered } from "./support/dom.tsx";

/**
 * The new pieces of the portal design (docs/product/portal-design-2026.md):
 * the store status in the top bar, the side sheet, the ticket's next-step
 * button with its prep-time stepper, and the dish catalogue's switch. The
 * server actions are stood in for.
 */
type Result = { ok: boolean; message: string | null };
const calls: { name: string; args: unknown[] }[] = [];
let nextResult: Result = { ok: true, message: null };

const action =
  (name: string) =>
  async (...args: unknown[]): Promise<Result> => {
    calls.push({ name, args });
    return nextResult;
  };

mock.module(new URL("../src/lib/ops-actions.ts", import.meta.url).href, {
  namedExports: Object.fromEntries(["goBusy", "pauseBranch", "resumeBranch", "setBranchPrice"].map((n) => [n, action(n)])),
});
mock.module(new URL("../src/lib/actions.ts", import.meta.url).href, {
  namedExports: Object.fromEntries(
    ["endBusy", "advanceOrder", "setAvailability", "setInventory", "saveItem", "createCategory", "createItem", "deleteCategory", "uploadItemPhoto", "removeItemPhoto", "createOption", "createOptionGroup", "deleteItem", "deleteOption", "deleteOptionGroup", "updateOption"].map(
      (n) => [n, action(n)],
    ),
  ),
});

let status: typeof import("../src/components/store-status.tsx");
let sheet: typeof import("../src/components/side-sheet.tsx");
let stage: typeof import("../src/components/stage-actions.tsx");
let catalogue: typeof import("../src/components/menu-catalogue.tsx");
let ticket: typeof import("../src/components/pass-ticket.tsx");

before(async () => {
  status = await import("../src/components/store-status.tsx");
  sheet = await import("../src/components/side-sheet.tsx");
  stage = await import("../src/components/stage-actions.tsx");
  catalogue = await import("../src/components/menu-catalogue.tsx");
  ticket = await import("../src/components/pass-ticket.tsx");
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

const button = (label: string) => view!.byText(label, "button") as HTMLButtonElement;

const statusControl = (props: Partial<Parameters<typeof import("../src/components/store-status.tsx").StoreStatus>[0]> = {}) => (
  <status.StoreStatus
    branchId="b-1"
    isOpen
    busy={null}
    pause={null}
    busyChoices={[15, 30, 45]}
    pauseChoices={[15, 30, 60]}
    timezone="Africa/Kinshasa"
    locale="en"
    canChange
    {...props}
  />
);

describe("the store status in the top bar", () => {
  it("says which of open, busy, paused or closed the branch is", () => {
    assert.equal(status.storeState(true, null, null), "open");
    assert.equal(status.storeState(true, { extra_minutes: 15, until: null, started_at: null, seconds_left: 0 }, null), "busy");
    assert.equal(status.storeState(false, null, null), "closed");
    // A pause wins over busy and over the hours.
    assert.equal(
      status.storeState(false, { extra_minutes: 15, until: null, started_at: null, seconds_left: 0 }, { id: "p", started_at: "", until: null, seconds_left: null, reason: "" }),
      "paused",
    );
  });

  it("shows Open, and goes busy in two taps", async () => {
    view = await render(statusControl());
    assert.match(view.get("[data-store-status] button").textContent ?? "", /Open/);

    await click(view.get("[data-store-status] button"));
    await click(button("+30 min"));
    await settle();

    assert.deepEqual(calls, [{ name: "goBusy", args: ["b-1", 30] }]);
  });

  it("shows busy with its minutes, and ends it", async () => {
    const until = new Date(Date.now() + 3_600_000).toISOString();
    view = await render(statusControl({ busy: { extra_minutes: 15, until, started_at: null, seconds_left: 3600 } }));
    assert.match(view.get("[data-store-status] button").textContent ?? "", /Busy \+15 min/);

    await click(view.get("[data-store-status] button"));
    await click(button("End busy mode"));
    await settle();

    assert.equal(calls[0].name, "endBusy");
  });

  it("pauses for the rest of the day, and takes orders again", async () => {
    view = await render(statusControl());
    await click(view.get("[data-store-status] button"));
    await click(button("Pause for the rest of the day"));
    await settle();
    assert.equal(calls[0].name, "pauseBranch");
    assert.equal(calls[0].args[1], null);

    await view.unmount();
    calls.length = 0;
    view = await render(statusControl({ pause: { id: "p-1", started_at: new Date().toISOString(), until: null, seconds_left: null, reason: "" } }));
    assert.match(view.get("[data-store-status] button").textContent ?? "", /Paused/);
    await click(view.get("[data-store-status] button"));
    await click(button("Take orders again now"));
    await settle();
    assert.deepEqual(calls, [{ name: "resumeBranch", args: ["b-1"] }]);
  });

  it("keeps the change's failure on screen", async () => {
    nextResult = { ok: false, message: "The branch is closed for good." };
    view = await render(statusControl());
    await click(view.get("[data-store-status] button"));
    await click(button("+15 min"));
    await settle();
    assert.match(view.text(), /The branch is closed for good\./);
  });

  it("only shows the state to someone who may not change it", async () => {
    view = await render(statusControl({ canChange: false }));
    assert.equal(view.container.querySelectorAll("button").length, 0);
    assert.match(view.text(), /Open/);
  });

  it("is in French too", async () => {
    view = await render(statusControl({ busy: { extra_minutes: 30, until: new Date(Date.now() + 60_000).toISOString(), started_at: null, seconds_left: 60 } }), "fr");
    assert.match(view.text(), /Occupé \+30 min/);
  });
});

describe("the side sheet", () => {
  it("has a name, closes with Escape and with its button, and renders nothing when shut", async () => {
    let closed = 0;
    view = await render(
      <sheet.SideSheet open title="Cheese burger" onClose={() => closed++}>
        <p>Inside</p>
      </sheet.SideSheet>,
    );

    const dialog = view.get('[role="dialog"]');
    assert.equal(dialog.getAttribute("aria-modal"), "true");
    assert.equal(document.getElementById(dialog.getAttribute("aria-labelledby")!)?.textContent, "Cheese burger");

    await act(async () => {
      document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", bubbles: true }));
    });
    assert.equal(closed, 1);

    await click(view.get('button[aria-label="Close"]:not([tabindex="-1"])'));
    assert.equal(closed, 2);

    await view.unmount();
    view = await render(
      <sheet.SideSheet open={false} title="Shut" onClose={() => {}}>
        <p>Hidden</p>
      </sheet.SideSheet>,
    );
    assert.equal(view.container.querySelector('[role="dialog"]'), null);
  });

  it("asks before closing over unsaved work", async () => {
    let closed = 0;
    const original = window.confirm;
    let asked = 0;
    window.confirm = () => {
      asked++;
      return false;
    };
    try {
      view = await render(
        <sheet.SideSheet open title="Dish" onClose={() => closed++}>
          <form data-unsaved="true" />
        </sheet.SideSheet>,
      );
      await click(view.get('button[aria-label="Close"]:not([tabindex="-1"])'));
      assert.equal(asked, 1);
      assert.equal(closed, 0, "kept open when the person says no");
    } finally {
      window.confirm = original;
    }
  });
});

describe("a ticket's next step", () => {
  it("accepts with the preparation time chosen on the stepper", async () => {
    view = await render(<stage.StageActions orderId="o-1" stages={["accepted", "cancelled"]} layout="ticket" preparationMinutes={20} />);

    assert.ok(button("Accept · 20 min"));
    await click(view.get('button[aria-label="5 minutes more"]'));
    await click(view.get('button[aria-label="5 minutes more"]'));
    await click(view.get('button[aria-label="5 minutes less"]'));
    await click(button("Accept · 25 min"));
    await settle();

    assert.equal(calls.length, 1);
    assert.equal(calls[0].name, "advanceOrder");
    assert.equal(calls[0].args[0], "o-1");
    assert.equal(calls[0].args[1], "accepted");
    assert.equal(calls[0].args[4], 25);
  });

  it("keeps the other stages and cancelling under More", async () => {
    view = await render(<stage.StageActions orderId="o-2" stages={["preparing", "ready", "cancelled"]} layout="ticket" />);

    assert.ok(button("Start cooking"));
    assert.equal(view.container.querySelector('button[aria-label="5 minutes more"]'), null, "no stepper once accepted");
    await click(view.get('button[aria-label="More actions"]'));
    await click(button("Mark ready for pickup"));
    await settle();

    assert.deepEqual(calls.map((c) => c.args.slice(0, 2)), [["o-2", "ready"]]);
    assert.equal(calls[0].args[4], undefined, "no preparation time sent for a later stage");
  });

  it("starts at the branch's suggested time, to the minute, and says it is a suggestion", async () => {
    view = await render(<stage.StageActions orderId="o-3" stages={["accepted"]} layout="ticket" preparationMinutes={19} suggested />);

    assert.ok(button("Accept · 19 min"));
    assert.match(view.get("[data-suggested-prep]").textContent ?? "", /Suggested from your recent orders/);
    await click(view.get('button[aria-label="5 minutes more"]'));
    assert.ok(button("Accept · 25 min"));
  });

  it("says nothing about a suggestion when it starts at the usual time", async () => {
    view = await render(<stage.StageActions orderId="o-4" stages={["accepted"]} layout="ticket" preparationMinutes={15} />);

    assert.equal(view.container.querySelector("[data-suggested-prep]"), null);
  });

  it("shows Ready by with the minutes left, then how late it is", async () => {
    const now = Math.floor(Date.now() / 1000);
    view = await render(<ticket.ReadyBy at={new Date((now + 4 * 60) * 1000).toISOString()} label="16:05" renderedAt={now} />);
    assert.match(view.container.textContent ?? "", /Ready by 16:05/);
    assert.match(view.container.textContent ?? "", /4 min left/);
    await view.unmount();

    view = await render(<ticket.ReadyBy at={new Date((now - 3 * 60) * 1000).toISOString()} label="15:58" renderedAt={now} />);
    assert.match(view.container.textContent ?? "", /Late by 3 min/);
  });

  it("says a long delay in hours or days, not thousands of minutes (staging: Late by 4369 min)", async () => {
    const now = Math.floor(Date.now() / 1000);
    view = await render(<ticket.ReadyBy at={new Date((now - 133 * 60) * 1000).toISOString()} label="15:58" renderedAt={now} />);
    assert.match(view.container.textContent ?? "", /Late by 2 h 13 min/);
    await view.unmount();
    view = await render(<ticket.ReadyBy at={new Date((now - 4369 * 60) * 1000).toISOString()} label="15:58" renderedAt={now} />);
    assert.match(view.container.textContent ?? "", /Late by 3 days/);
  });

  it("turns the clock amber, then tomato, as an order waits", () => {
    assert.equal(ticket.heat("new", 1, 20), "calm");
    assert.equal(ticket.heat("new", 4, 20), "warm");
    assert.equal(ticket.heat("new", 7, 20), "late");
    assert.equal(ticket.heat("preparing", 16, 20), "warm");
    assert.equal(ticket.heat("preparing", 21, 20), "late");
    assert.equal(ticket.heat("out", 90, 20), "calm");
    assert.equal(ticket.elapsed(247), "4:07");
    assert.equal(ticket.elapsed(3725), "1:02:05");
  });

  it("stops ticking seconds after two hours: hours, then days (staging: 440:53:17 on a ticket)", () => {
    assert.equal(ticket.elapsed(7199), "1:59:59");
    assert.equal(ticket.elapsed(7200), "2 h");
    assert.equal(ticket.elapsed(73 * 3600 + 555), "3 d");
    assert.equal(ticket.elapsed(440 * 3600), "18 d");
  });
});

describe("the dish catalogue", () => {
  const dish = {
    id: "i-1",
    name: "Lab Classic",
    description: "Beef, cheddar",
    price_centimes: 1_250_000,
    branch_price_centimes: null,
    effective_price_centimes: 1_250_000,
    image_url: null,
    image_variants: { thumb: null, medium: null },
    category_id: "c-1",
    position: 1,
    availability: "available" as const,
    availability_label: "Available",
    out_of_stock_until: null,
    is_orderable: true,
    stock_count: null,
    low_stock_threshold: null,
    is_low_stock: false,
    allergens: [],
    dietary: [],
    photos: [],
    serving_times: [],
    served_now: true,
    own_serving_times: [],
    modifier_groups: [],
  };
  const categories = [{ id: "c-1", name: "Burgers", position: 1, serving_times: [], items: [dish] }] as never;

  it("sells out a dish from its switch, at once", async () => {
    view = await render(<catalogue.MenuCatalogue branchId="b-1" branchName="Gombe" categories={categories} canEdit />);
    const toggle = view.get('[role="switch"]');
    assert.equal(toggle.getAttribute("aria-checked"), "true");

    await click(toggle);
    await settle();

    assert.deepEqual(calls, [{ name: "setAvailability", args: ["b-1", "i-1", "out_of_stock_until_open"] }]);
    assert.equal(view.get('[role="switch"]').getAttribute("aria-checked"), "false");
  });

  it("opens the dish's sheet with its details, availability, options and photo", async () => {
    view = await render(<catalogue.MenuCatalogue branchId="b-1" branchName="Gombe" categories={categories} canEdit />);
    await click(view.byText("Lab Classic", "button"));

    const dialog = view.get('[role="dialog"]');
    for (const section of ["Details", "Availability and branch price", "Options", "Photo"]) {
      assert.match(dialog.textContent ?? "", new RegExp(section));
    }
    await type(view.get('input[aria-label="Price in francs for Lab Classic"]'), "13000");
    await click(button("Save"));
    await settle();
    assert.deepEqual(calls, [{ name: "saveItem", args: ["b-1", "i-1", { price_centimes: 1_300_000 }] }]);
  });

  it("changes several dishes at once from the bar", async () => {
    view = await render(<catalogue.MenuCatalogue branchId="b-1" branchName="Gombe" categories={categories} canEdit />);
    await click(view.get('input[aria-label="Select Lab Classic"]'));
    assert.match(view.text(), /1 dish selected/);
    await click(button("Hide"));
    await settle();
    assert.deepEqual(calls, [{ name: "setAvailability", args: ["b-1", "i-1", "hidden"] }]);
  });
});

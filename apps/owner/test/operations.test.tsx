/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it, mock } from "node:test";

import { act } from "react";

import { click, render, settle, submit, type, type Rendered } from "./support/dom.tsx";
import type { Setup } from "../src/lib/types.ts";

/**
 * Busy mode, taking an item off an order, the setup checklist and the public
 * application form (audits G-120, G-131), rendered and used the way an owner
 * uses them. The server actions are stood in for; what they send is checked
 * in test/operations-actions.test.ts.
 */
type Result = { ok: boolean; message: string | null };

const calls: { name: string; args: unknown[] }[] = [];
let nextResult: Result = { ok: true, message: null };

function action(name: string) {
  return async (...args: unknown[]): Promise<Result> => {
    calls.push({ name, args });
    return nextResult;
  };
}

mock.module(new URL("../src/lib/actions.ts", import.meta.url).href, {
  namedExports: Object.fromEntries(
    ["setBusy", "endBusy", "adjustOrder", "saveProfile", "addBranch", "submitSetup", "applyToJoin"].map((name) => [
      name,
      action(name),
    ]),
  ),
});

let busy: typeof import("../src/components/busy-controls.tsx");
let adjust: typeof import("../src/components/adjust-order.tsx");
let setup: typeof import("../src/components/setup-forms.tsx");
let apply: typeof import("../src/app/apply/page.tsx");

before(async () => {
  busy = await import("../src/components/busy-controls.tsx");
  adjust = await import("../src/components/adjust-order.tsx");
  setup = await import("../src/components/setup-forms.tsx");
  apply = await import("../src/app/apply/page.tsx");
});

let view: Rendered | null = null;

beforeEach(() => {
  calls.length = 0;
  nextResult = { ok: true, message: null };
  // The screens ask before changing an order; the owner says yes.
  globalThis.confirm = () => true;
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

/** Pick an option, as a person would: React sees a change event. */
async function choose(element: HTMLSelectElement | undefined, value: string): Promise<void> {
  assert.ok(element, "the list is on screen");
  await act(async () => {
    Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, "value")?.set?.call(element, value);
    element.dispatchEvent(new Event("change", { bubbles: true }));
  });
}

const button = (label: string) => view!.byText(label, "button") as HTMLButtonElement;

describe("busy mode (G-131)", () => {
  it("turns on with the chosen extra minutes and duration", async () => {
    view = await render(<busy.BusyControls branchId="b-1" busy={null} preparationMinutes={20} locale="en" />);

    assert.match(view.text(), /usual 20 minutes/);

    const [extra, duration] = Array.from(view.container.querySelectorAll("select")) as HTMLSelectElement[];
    await choose(extra, "30");
    await choose(duration, "120");
    await click(button("Turn on busy mode"));
    await settle();

    assert.deepEqual(calls, [{ name: "setBusy", args: ["b-1", 30, 120] }]);
  });

  it("shows it is on and switches it off", async () => {
    view = await render(
      <busy.BusyControls branchId="b-1" busy={{ extra_minutes: 20, until: "2026-12-03T10:00:00+00:00" }} preparationMinutes={20} locale="en" />,
    );

    assert.match(view.text(), /Busy: \+20 min/);
    await click(button("End busy mode"));
    await settle();

    assert.deepEqual(calls, [{ name: "endBusy", args: ["b-1"] }]);
  });

  it("shows the API's reason when it refuses", async () => {
    nextResult = { ok: false, message: "Choose at most 90 minutes." };
    view = await render(<busy.BusyControls branchId="b-1" busy={null} preparationMinutes={null} locale="en" />);

    await click(button("Turn on busy mode"));
    await settle();

    assert.match(view.text(), /Choose at most 90 minutes\./);
  });
});

describe("taking an item off an order (G-131)", () => {
  const lines = [
    { id: "l-1", name: "Lab Classic", quantity: 2 },
    { id: "l-2", name: "Fries", quantity: 1 },
  ];

  it("takes the chosen quantity of the chosen line off, with a reason", async () => {
    view = await render(<adjust.AdjustOrder orderId="o-1" lines={lines} />);
    await click(button("Take an item off"));

    const [item, reason] = Array.from(view.container.querySelectorAll("select")) as HTMLSelectElement[];
    await choose(item, "l-1");
    await type(view.get('input[type="number"]'), "2");
    await choose(reason, "customer_asked");
    await click(button("Take it off"));
    assert.equal(calls.length, 0, "the first press asks on the page");
    assert.match(view.text(), /Take 2× Lab Classic off this order\?/);
    await click(button("Yes, take it off"));
    await settle();

    assert.equal(calls.length, 1);
    assert.equal(calls[0]?.name, "adjustOrder");
    assert.deepEqual(calls[0]?.args.slice(0, 5), ["o-1", "l-1", 2, "customer_asked", ""]);
    assert.match(view.text(), /The customer has been told/);
  });

  it("never asks for more than the line holds", async () => {
    view = await render(<adjust.AdjustOrder orderId="o-1" lines={lines} />);
    await click(button("Take an item off"));

    const [item] = Array.from(view.container.querySelectorAll("select")) as HTMLSelectElement[];
    await choose(item, "l-2");
    await type(view.get('input[type="number"]'), "9");
    await click(button("Take it off"));
    await click(button("Yes, take it off"));
    await settle();

    assert.equal(calls[0]?.args[2], 1);
  });

  it("does nothing when the owner says no, without the browser's pop-up (S12)", async () => {
    globalThis.confirm = () => {
      throw new Error("The browser's pop-up was used.");
    };
    view = await render(<adjust.AdjustOrder orderId="o-1" lines={lines} />);
    await click(button("Take an item off"));
    await click(button("Take it off"));
    await click(button("Cancel"));
    await settle();

    assert.equal(calls.length, 0);
    assert.ok(button("Take it off"), "back to the form");
  });
});

describe("restaurant setup (G-120)", () => {
  const pending: Setup = {
    id: "r-1",
    name: "Mama's Kitchen",
    status: "pending",
    description: null,
    cuisine: null,
    ready: false,
    submitted_at: null,
    steps: [
      { key: "profile", done: false },
      { key: "branch", done: true },
      { key: "hours", done: false },
      { key: "menu", done: false },
    ],
  };

  it("shows each step and refuses to go live until they are done", async () => {
    view = await render(<setup.SetupForms setup={pending} />);

    assert.match(view.text(), /Describe your restaurant/);
    assert.match(view.text(), /Add at least one dish to the menu/);
    assert.equal(button("Ask to go live").disabled, true);
  });

  it("says how many dishes the menu step counted (S9)", async () => {
    view = await render(
      <setup.SetupForms setup={{ ...pending, steps: pending.steps.map((s) => (s.key === "menu" ? { ...s, done: true, count: 7 } : s)) }} />,
    );

    assert.match(view.text(), /Menu7 dishes/);
  });

  it("saves the profile and adds a branch from its position", async () => {
    view = await render(<setup.SetupForms setup={pending} />);

    await type(view.get("textarea"), "Home cooking from Kinshasa.");
    await click(button("Save"));
    await settle();

    // A further branch is folded away once the first exists (agreed design).
    await click(button("Add a branch"));
    const inputs = Array.from(view.container.querySelectorAll("#add-branch input")) as HTMLInputElement[];
    const [name, address, , , lat, lng] = inputs;
    await type(name!, "Gombe");
    await type(address!, "12 Avenue du Commerce");
    await type(lat!, "-4.3167");
    await type(lng!, "15.3");
    await click(button("Add branch"));
    await settle();

    assert.deepEqual(calls[0], { name: "saveProfile", args: ["r-1", "Home cooking from Kinshasa.", ""] });
    assert.equal(calls[1]?.name, "addBranch");
    assert.deepEqual((calls[1]?.args[1] as Record<string, unknown>).lat, -4.3167);
    assert.deepEqual((calls[1]?.args[1] as Record<string, unknown>).city, "Kinshasa");
  });

  it("explains what is wrong with a new branch instead of greying the button out (S13)", async () => {
    view = await render(<setup.SetupForms setup={pending} />);
    // A further branch is folded away once the first exists (agreed design).
    await click(button("Add a branch"));
    const inputs = Array.from(view.container.querySelectorAll("#add-branch input")) as HTMLInputElement[];
    const [name, address, , , lat, lng, prep] = inputs;

    // Nothing typed: Add branch says what is missing.
    assert.equal(button("Add branch").disabled, false);
    await click(button("Add branch"));
    assert.match(view.text(), /Pick the branch's spot on the map/);
    assert.match(view.text(), /Fill in this box\./);

    await type(name!, "Gombe");
    await type(address!, "12 Avenue du Commerce");
    await type(lat!, "-95");
    await type(lng!, "15.3");
    await type(prep!, "200");
    await click(button("Add branch"));
    assert.match(view.text(), /Latitude goes from -90 to 90/);
    assert.match(view.text(), /whole minutes from 5 to 180/);
    assert.equal(calls.filter((c) => c.name === "addBranch").length, 0, "nothing sent while wrong");

    await type(lat!, "-4.3167");
    await type(prep!, "25");
    await click(button("Add branch"));
    await settle();
    const sent = calls.find((c) => c.name === "addBranch")!;
    assert.equal((sent.args[1] as Record<string, unknown>).preparation_minutes, 25);
  });

  it("shows a map to pick the spot", async () => {
    view = await render(<setup.SetupForms setup={pending} />);
    await click(button("Add a branch"));

    assert.ok(view.get('[role="application"][aria-label="Map: click where the branch is"]'));
  });

  it("asks to go live once ready", async () => {
    view = await render(<setup.SetupForms setup={{ ...pending, ready: true, steps: pending.steps.map((s) => ({ ...s, done: true })) }} />);

    await click(button("Ask to go live"));
    await settle();

    assert.deepEqual(calls, [{ name: "submitSetup", args: ["r-1"] }]);
  });
});

describe("applying to join (G-120)", () => {
  it("sends the application and thanks the restaurant", async () => {
    view = await render(<apply.default />);

    await type(view.get("#restaurant_name"), "Mama's Kitchen");
    await type(view.get("#contact_name"), "Didier Mbala");
    await type(view.get("#email"), "didier@mama.test");
    await type(view.get("#phone"), "+243 850 000 111");
    await type(view.get("#address"), "12 Avenue du Commerce");
    await submit(view.get("form"));
    await settle();

    assert.equal(calls[0]?.name, "applyToJoin");
    assert.equal((calls[0]?.args[0] as Record<string, unknown>).city, "Kinshasa");
    assert.match(view.text(), /Application received/);
  });

  it("is in French for a French reader", async () => {
    view = await render(<apply.default />, "fr");

    assert.match(view.text(), /Mettez votre restaurant sur TastyLife/);
  });
});

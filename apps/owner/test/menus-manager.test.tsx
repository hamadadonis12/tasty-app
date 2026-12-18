/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it, mock } from "node:test";

import { click, render, settle, type, type Rendered } from "./support/dom.tsx";
import type { MenusPayload } from "../src/lib/ops-types.ts";

/** The Menus page (staging report, S12): answers beside the button, questions on the page. */
type Result = { ok: boolean; message: string | null };
const calls: { name: string; args: unknown[] }[] = [];
let nextResult: Result = { ok: true, message: null };

mock.module(new URL("../src/lib/ops-actions.ts", import.meta.url).href, {
  namedExports: Object.fromEntries(
    ["assignMenu", "copyMenu", "createMenu", "deleteMenu", "renameMenu", "saveMenuServingTimes"].map((name) => [
      name,
      async (...args: unknown[]) => {
        calls.push({ name, args });
        return nextResult;
      },
    ]),
  ),
});

let menus: typeof import("../src/components/menus-manager.tsx");

before(async () => {
  menus = await import("../src/components/menus-manager.tsx");
});

let view: Rendered | null = null;

beforeEach(() => {
  calls.length = 0;
  nextResult = { ok: true, message: null };
  globalThis.confirm = () => {
    throw new Error("The browser's pop-up was used.");
  };
});

afterEach(async () => {
  await view?.unmount();
  view = null;
});

const data: MenusPayload = {
  branch: { id: "b-1", name: "Gombe" },
  branches: [{ id: "b-1", name: "Gombe" }],
  menus: [
    { id: "m-1", name: "Breakfast", description: null, position: 0, sold_here: true, branch_ids: ["b-1"], shared: false, section_count: 2, serving_times: [] },
  ],
};

const button = (label: string) => view!.byText(label, "button") as HTMLButtonElement;

describe("the Menus page", () => {
  it("says Saved beside Save times, or why not", async () => {
    view = await render(<menus.MenusManager branchId="b-1" data={data} canEdit />);
    // A menu's settings open from its card.
    await click(button("Edit"));

    await click(button("Add a time"));
    const [from, until] = Array.from(view.container.querySelectorAll('input[type="time"]')) as HTMLInputElement[];
    await type(from!, "07:00");
    await type(until!, "11:00");
    await click(button("Save times"));
    await settle();
    assert.equal(calls[0]?.name, "saveMenuServingTimes");
    assert.match(view.text(), /Saved\./);

    nextResult = { ok: false, message: "A serving time must end after it starts." };
    await type(until!, "10:30");
    await click(button("Save times"));
    await settle();
    assert.match(view.text(), /A serving time must end after it starts\./);
  });

  it("asks on the page before deleting a menu", async () => {
    view = await render(<menus.MenusManager branchId="b-1" data={data} canEdit />);
    // A menu's settings open from its card.
    await click(button("Edit"));

    await click(button("Delete"));
    assert.equal(calls.length, 0);
    await click(button('Yes, delete the menu "Breakfast"'));
    await settle();

    assert.deepEqual(calls, [{ name: "deleteMenu", args: ["b-1", "m-1"] }]);
  });
});

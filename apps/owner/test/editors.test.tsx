/** @jsxRuntime automatic @jsxImportSource react */
import assert from "node:assert/strict";
import { afterEach, before, beforeEach, describe, it, mock } from "node:test";

import { click, render, settle, submit, type, type Rendered } from "./support/dom.tsx";
import type { MenuItem, StaffMember } from "../src/lib/types.ts";

/**
 * The menu editor, the options editor and the staff manager, rendered and
 * used the way an owner uses them (tracker OP-19). The server actions are
 * stood in for: these tests check what each screen asks for and what it
 * shows back, and test/server-actions.test.ts checks what the actions send.
 */
type Result = { ok: boolean; message: string | null; fields?: Record<string, string[]> };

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
    [
      "createCategory",
      "deleteCategory",
      "createItem",
      "uploadItemPhoto",
      "removeItemPhoto",
      "createOption",
      "createOptionGroup",
      "deleteItem",
      "deleteOption",
      "deleteOptionGroup",
      "updateOption",
      "addStaff",
      "removeStaff",
      "setStaffBranches",
      "saveItem",
      "setAvailability",
      "setInventory",
    ].map((name) => [name, action(name)]),
  ),
});

let menu: typeof import("../src/components/menu-editor.tsx");
let options: typeof import("../src/components/options-editor.tsx");
let staff: typeof import("../src/components/staff-manager.tsx");
let row: typeof import("../src/components/menu-item-row.tsx");

before(async () => {
  menu = await import("../src/components/menu-editor.tsx");
  options = await import("../src/components/options-editor.tsx");
  staff = await import("../src/components/staff-manager.tsx");
  row = await import("../src/components/menu-item-row.tsx");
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

const button = (label: string) => view!.byText(label, "button");

describe("adding to the menu (NF-126)", () => {
  it("adds a category with the name trimmed, then empties the box", async () => {
    view = await render(<menu.AddCategoryForm branchId="b-1" />);
    const box = view.get("#new-category") as HTMLInputElement;

    assert.equal((button("Add category") as HTMLButtonElement).disabled, true, "nothing to add yet");

    await type(box, "  Desserts ");
    await submit(view.get("form"));
    await settle();

    assert.deepEqual(calls, [{ name: "createCategory", args: ["b-1", "Desserts"] }]);
    assert.equal(box.value, "");
  });

  it("shows the API's reason when a category is refused, and keeps what was typed", async () => {
    nextResult = { ok: false, message: "That name is already used." };
    view = await render(<menu.AddCategoryForm branchId="b-1" />);
    const box = view.get("#new-category") as HTMLInputElement;

    await type(box, "Desserts");
    await submit(view.get("form"));
    await settle();

    assert.match(view.text(), /That name is already used\./);
    assert.equal(box.value, "Desserts");
  });

  it("adds a dish with its price in francs sent as centimes", async () => {
    view = await render(<menu.AddItemForm branchId="b-1" categoryId="c-1" />);
    await click(button("Add a dish"));

    await type(view.get('input[aria-label="Dish name"]'), "Lab Classic");
    await type(view.get('input[inputmode="decimal"]'), "12 500");
    await submit(view.get("form"));
    await settle();

    assert.deepEqual(calls, [
      { name: "createItem", args: ["b-1", { category_id: "c-1", name: "Lab Classic", price_centimes: 1_250_000 }] },
    ]);
    // Closed again once added.
    assert.equal(view.container.querySelector("form"), null);
  });

  it("will not add a dish without a usable price", async () => {
    view = await render(<menu.AddItemForm branchId="b-1" categoryId="c-1" />);
    await click(button("Add a dish"));

    await type(view.get('input[aria-label="Dish name"]'), "Lab Classic");
    await submit(view.get("form"));
    await settle();

    assert.equal(calls.length, 0);
  });

  it("says beside each box what is wrong instead of refusing in silence (report item 13)", async () => {
    view = await render(<menu.AddItemForm branchId="b-1" categoryId="c-1" />);
    await click(button("Add a dish"));
    const price = view.get('input[inputmode="decimal"]') as HTMLInputElement;

    // Pressing Add on an empty form names both problems.
    await submit(view.get("form"));
    await settle();
    assert.match(view.text(), /Give it a name\./);
    assert.match(view.text(), /Enter a price\./);

    // A minus sign is kept and refused, not quietly dropped.
    await type(price, "-500");
    assert.equal(price.value, "-500");
    assert.match(view.text(), /A price cannot be below zero\./);
    assert.equal(price.getAttribute("aria-invalid"), "true");

    await type(price, "12abc");
    assert.match(view.text(), /Use numbers only/);
    await type(price, "12.345");
    assert.match(view.text(), /at most 2 digits/);
    await type(price, "2000000");
    assert.match(view.text(), /highest price is 1 000 000 FC/);

    await submit(view.get("form"));
    await settle();
    assert.equal(calls.length, 0, "nothing is sent while a box is wrong");
  });

  it("shows the API's refusal beside the field it is about", async () => {
    nextResult = { ok: false, message: "That name is already used.", fields: { name: ["That name is already used."] } } as Result;
    view = await render(<menu.AddItemForm branchId="b-1" categoryId="c-1" />);
    await click(button("Add a dish"));

    await type(view.get('input[aria-label="Dish name"]'), "Lab Classic");
    await type(view.get('input[inputmode="decimal"]'), "8500");
    await submit(view.get("form"));
    await settle();

    assert.match(view.text(), /That name is already used\./);
    assert.equal(view.container.querySelector('[role="alert"]'), null, "said once, beside the name");
  });
});

describe("removing an empty category (report item 17)", () => {
  it("asks on the page, then removes it", async () => {
    view = await render(<menu.RemoveCategoryButton branchId="b-1" categoryId="c-9" categoryName="Desserts" />);

    await click(button("Remove category"));
    assert.equal(calls.length, 0, "the first press only asks");
    await click(button("Yes, remove Desserts"));
    await settle();

    assert.deepEqual(calls, [{ name: "deleteCategory", args: ["b-1", "c-9"] }]);
  });

  it("shows the refusal when the category is not empty after all", async () => {
    nextResult = { ok: false, message: "This category still has 1 dish. Move or remove it first." };
    view = await render(<menu.RemoveCategoryButton branchId="b-1" categoryId="c-9" categoryName="Desserts" />);

    await click(button("Remove category"));
    await click(button("Yes, remove Desserts"));
    await settle();

    assert.match(view.text(), /still has 1 dish/);
  });
});

describe("a dish's photo (S15)", () => {
  it("describes the photo and can take it off after asking", async () => {
    view = await render(<menu.PhotoUpload branchId="b-1" itemId="i-1" itemName="Lab Classic" imageUrl="https://img.example/1.jpg" />);

    assert.equal(view.get("img").getAttribute("alt"), "Photo of Lab Classic");
    await click(button("Remove photo"));
    assert.equal(calls.length, 0);
    await click(button("Yes, remove the photo of Lab Classic"));
    await settle();
    assert.deepEqual(calls, [{ name: "removeItemPhoto", args: ["b-1", "i-1"] }]);
  });

  it("offers no Remove when there is no photo", async () => {
    view = await render(<menu.PhotoUpload branchId="b-1" itemId="i-1" itemName="Lab Classic" imageUrl={null} />);

    assert.equal(view.container.querySelector("img"), null);
    assert.doesNotMatch(view.text(), /Remove photo/);
  });
});

describe("editing a dish (report item 13)", () => {
  it("explains a blank name or a negative price and keeps Save off", async () => {
    view = await render(<row.MenuItemRow branchId="b-1" item={{ ...item, modifier_groups: [] }} />);
    const save = button("Save") as HTMLButtonElement;
    const price = view.get('input[inputmode="decimal"]') as HTMLInputElement;

    await type(price, "-500");
    assert.equal(price.value, "-500");
    assert.match(view.text(), /A price cannot be below zero\./);
    assert.equal(save.disabled, true);

    await type(price, "9000");
    await type(view.get('input[aria-label="Name of Lab Classic"]'), "  ");
    assert.match(view.text(), /Give it a name\./);
    assert.equal(save.disabled, true);
  });

  it("saves a price before discount only when it is above the price, and clears it", async () => {
    view = await render(<row.MenuItemRow branchId="b-1" item={{ ...item, modifier_groups: [] }} />);
    const save = button("Save") as HTMLButtonElement;
    const was = view.get('input[aria-label="Price before discount for Lab Classic"]') as HTMLInputElement;

    await type(was, "10000");
    assert.match(view.text(), /Must be higher than the price\./);
    assert.equal(save.disabled, true);

    await type(was, "15000");
    await click(save);
    await settle();
    assert.deepEqual(calls, [{ name: "saveItem", args: ["b-1", "i-1", { compare_at_centimes: 1_500_000 }] }]);
  });

  it("removes a saved price before discount when the box is emptied", async () => {
    view = await render(<row.MenuItemRow branchId="b-1" item={{ ...item, compare_at_centimes: 1_500_000, modifier_groups: [] }} />);
    await type(view.get('input[aria-label="Price before discount for Lab Classic"]'), "");
    await click(button("Save"));
    await settle();
    assert.deepEqual(calls, [{ name: "saveItem", args: ["b-1", "i-1", { compare_at_centimes: null }] }]);
  });
});

const item: MenuItem = {
  id: "i-1",
  name: "Lab Classic",
  description: null,
  price_centimes: 1_250_000,
  image_url: null,
  position: 1,
  availability: "available",
  availability_label: "Available",
  out_of_stock_until: null,
  is_orderable: true,
  stock_count: null,
  low_stock_threshold: null,
  is_low_stock: false,
  modifier_groups: [
    {
      id: "g-1",
      name: "Sauce",
      required: true,
      min_select: 1,
      max_select: 1,
      modifiers: [{ id: "o-1", name: "Pili-pili", price_delta_centimes: 50_000 }],
    },
  ],
};

describe("a dish's choices (NF-027)", () => {
  it("shows staff the choices read-only, with no controls", async () => {
    view = await render(<options.OptionsEditor branchId="b-1" item={item} canEdit={false} />);

    assert.match(view.text(), /Pili-pili/);
    assert.equal(view.container.querySelectorAll("button").length, 0);
    assert.equal(view.container.querySelectorAll("input").length, 0);
  });

  it("changes an option's extra price, enabled only once it has changed", async () => {
    view = await render(<options.OptionsEditor branchId="b-1" item={item} canEdit />);
    const save = button("Save") as HTMLButtonElement;
    const price = view.container.querySelector<HTMLInputElement>('li li input[inputmode="decimal"]')!;

    assert.equal(price.value, "500");
    assert.equal(save.disabled, true);

    await type(price, "750");
    assert.equal(save.disabled, false);
    await click(save);
    await settle();

    assert.deepEqual(calls, [{ name: "updateOption", args: ["b-1", "o-1", { price_delta_centimes: 75_000 }] }]);
  });

  it("adds a required group with a minimum of one", async () => {
    view = await render(<options.OptionsEditor branchId="b-1" item={item} canEdit />);

    await type(view.get('input[aria-label="Group name (e.g. Size, Sauce)"]'), " Drink ");
    await click(view.get('input[type="checkbox"]'));
    await type(view.get('input[inputmode="numeric"]'), "2");
    await submit(view.get('input[aria-label="Group name (e.g. Size, Sauce)"]').closest("form")!);
    await settle();

    assert.deepEqual(calls, [
      { name: "createOptionGroup", args: ["b-1", "i-1", { name: "Drink", required: true, min_select: 1, max_select: 2 }] },
    ]);
  });

  it("asks before removing a dish", async () => {
    view = await render(<options.OptionsEditor branchId="b-1" item={item} canEdit />);

    await click(button("Remove this dish"));
    assert.equal(calls.length, 0, "the first click only asks");

    await click(view.byText("Yes, remove Lab Classic from every branch", "button"));
    await settle();

    assert.deepEqual(calls, [{ name: "deleteItem", args: ["b-1", "i-1"] }]);
  });
});

const branches = [
  { id: "b-1", name: "Gombe" },
  { id: "b-2", name: "Limete" },
];

const members: StaffMember[] = [
  {
    id: "u-1",
    name: "Didier",
    email: "didier@example.cd",
    role: "owner",
    suspended: false,
    branches: [],
    covers_every_branch: true,
  },
  {
    id: "u-2",
    name: "Grace",
    email: "grace@example.cd",
    role: "staff",
    suspended: false,
    branches: [{ id: "b-1", name: "Gombe" }],
    covers_every_branch: false,
  },
];

describe("staff (NF-125)", () => {
  it("cannot change or remove the owner", async () => {
    view = await render(<staff.StaffManager restaurantId="r-1" branches={branches} members={[members[0]]} />);

    assert.equal(view.container.querySelector("li button"), null);
  });

  it("saves a member's branches only after a change", async () => {
    view = await render(<staff.StaffManager restaurantId="r-1" branches={branches} members={members} />);
    // Each member opens with Change (agreed design).
    await click(view.byText("Change", "button"));
    const save = view.byText("Save", "button") as HTMLButtonElement;

    assert.equal(save.disabled, true);
    await click(view.get("#m-u-2-b-2"));
    assert.equal(save.disabled, false);
    await click(save);
    await settle();

    assert.deepEqual(calls, [{ name: "setStaffBranches", args: ["r-1", "u-2", ["b-1", "b-2"]] }]);
  });

  it("invites a new member as staff, for the branches ticked", async () => {
    view = await render(<staff.StaffManager restaurantId="r-1" branches={branches} members={members} />);
    await click(view.byText("+ Invite", "button"));
    const form = view.get('input[type="email"]').closest("form")!;

    await type(view.get('input[aria-label="Full name"]'), " Aimée ");
    await type(view.get('input[type="email"]'), "aimee@example.cd");
    await click(view.get("#new-r-1-b-2"));
    await submit(form);
    await settle();

    assert.deepEqual(calls, [
      { name: "addStaff", args: ["r-1", { name: "Aimée", email: "aimee@example.cd", branch_ids: ["b-2"] }] },
    ]);
    assert.match(view.text(), /aimee@example\.cd/);
  });

  it("will not invite without a real email address", async () => {
    view = await render(<staff.StaffManager restaurantId="r-1" branches={branches} members={members} />);
    await click(view.byText("+ Invite", "button"));

    await type(view.get('input[aria-label="Full name"]'), "Aimée");
    await type(view.get('input[type="email"]'), "aimee");
    await submit(view.get('input[type="email"]').closest("form")!);
    await settle();

    assert.equal(calls.length, 0);
  });
});

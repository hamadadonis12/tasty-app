import assert from "node:assert/strict";
import { before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";

/**
 * The server actions behind the menu, options and staff screens (tracker
 * OP-19): the request each one sends to the API, the page it refreshes, and
 * the sentence it hands back when the API refuses.
 */
let actions: typeof import("../src/lib/actions.ts");

before(async () => {
  actions = await import("../src/lib/actions.ts");
});

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_owner_session", { value: "tok-1" });
});

const last = () => apiCalls[apiCalls.length - 1];

describe("the menu (NF-126, NF-027)", () => {
  it("adds a category to the branch on screen, with the session's token", async () => {
    assert.deepEqual(await actions.createCategory("b-1", "Desserts"), { ok: true, message: null });

    assert.equal(last().method, "POST");
    assert.equal(last().path, "/owner/branches/b-1/menu/categories");
    assert.deepEqual(last().body, { name: "Desserts" });
    assert.equal(last().headers.authorization, "Bearer tok-1");
    assert.deepEqual(revalidated, ["/menu"]);
  });

  it("removes a category at its own address (report item 17)", async () => {
    assert.deepEqual(await actions.deleteCategory("b-1", "c-9"), { ok: true, message: null });

    assert.equal(last().method, "DELETE");
    assert.equal(last().path, "/owner/branches/b-1/menu/categories/c-9");
    assert.deepEqual(revalidated, ["/menu"]);
  });

  it("adds a dish with its price in centimes", async () => {
    await actions.createItem("b-1", { category_id: "c-1", name: "Lab Classic", price_centimes: 1_250_000 });

    assert.equal(last().path, "/owner/branches/b-1/menu/items");
    assert.deepEqual(last().body, { category_id: "c-1", name: "Lab Classic", price_centimes: 1_250_000 });
  });

  it("refuses a photo that was not chosen, without calling the API", async () => {
    const form = new FormData();
    const result = await actions.uploadItemPhoto("b-1", "i-1", form);

    assert.equal(result.ok, false);
    assert.ok(result.message);
    assert.equal(apiCalls.length, 0);
  });

  it("sends a photo as a form, not as JSON", async () => {
    const form = new FormData();
    form.set("image", new File([new Uint8Array([1, 2, 3])], "dish.jpg", { type: "image/jpeg" }));

    await actions.uploadItemPhoto("b-1", "i-1", form);

    assert.equal(last().path, "/owner/branches/b-1/menu/items/i-1/image");
    assert.ok(last().body instanceof FormData);
    assert.equal(last().headers["content-type"], undefined, "the browser boundary is set by fetch itself");
  });

  it("writes options and groups to their own addresses", async () => {
    await actions.createOptionGroup("b-1", "i-1", { name: "Sauce", required: true, min_select: 1, max_select: 1 });
    await actions.createOption("b-1", "g-1", { name: "Pili-pili", price_delta_centimes: 50_000 });
    await actions.updateOption("b-1", "o-1", { price_delta_centimes: 75_000 });
    await actions.deleteOption("b-1", "o-1");
    await actions.deleteOptionGroup("b-1", "g-1");
    await actions.deleteItem("b-1", "i-1");

    assert.deepEqual(
      apiCalls.map((c) => `${c.method} ${c.path}`),
      [
        "POST /owner/branches/b-1/menu/items/i-1/option-groups",
        "POST /owner/branches/b-1/menu/option-groups/g-1/options",
        "PATCH /owner/branches/b-1/menu/options/o-1",
        "DELETE /owner/branches/b-1/menu/options/o-1",
        "DELETE /owner/branches/b-1/menu/option-groups/g-1",
        "DELETE /owner/branches/b-1/menu/items/i-1",
      ],
    );
    assert.deepEqual(apiCalls[2].body, { price_delta_centimes: 75_000 });
    assert.equal(apiCalls[3].body, null, "a removal sends no body");
  });

  it("hands back the API's field message when it refuses", async () => {
    apiAnswers(() =>
      apiError(422, "VALIDATION_FAILED", "The given data was invalid.", { name: ["That name is already used."] }),
    );

    assert.deepEqual(await actions.createCategory("b-1", "Desserts"), {
      ok: false,
      message: "That name is already used.",
      fields: { name: ["That name is already used."] },
    });
    assert.deepEqual(revalidated, [], "nothing changed, nothing to refresh");
  });

  it("says something useful when the API cannot be reached", async () => {
    apiAnswers(() => {
      throw new TypeError("fetch failed");
    });

    const result = await actions.deleteItem("b-1", "i-1");

    assert.equal(result.ok, false);
    assert.match(result.message ?? "", /TastyLife/);
  });
});

describe("staff (NF-125)", () => {
  it("invites a member as staff, never as an owner", async () => {
    await actions.addStaff("r-1", { name: "Grace", email: "grace@example.cd", branch_ids: ["b-1"] });

    assert.equal(last().path, "/owner/restaurants/r-1/staff");
    assert.deepEqual(last().body, { name: "Grace", email: "grace@example.cd", branch_ids: ["b-1"], role: "staff" });
    assert.deepEqual(revalidated, ["/staff"]);
  });

  it("no branch ticked means every branch", async () => {
    await actions.setStaffBranches("r-1", "u-2", []);
    assert.deepEqual(last().body, { branch_ids: [], all_branches: true });

    await actions.setStaffBranches("r-1", "u-2", ["b-2"]);
    assert.deepEqual(last().body, { branch_ids: ["b-2"] });
    assert.equal(last().method, "PATCH");
  });

  it("removes a member", async () => {
    await actions.removeStaff("r-1", "u-2");
    assert.equal(`${last().method} ${last().path}`, "DELETE /owner/restaurants/r-1/staff/u-2");
  });
});

describe("orders", () => {
  it("sends a cancellation with the reason the customer is told, and one key per tap (NF-026, NF-123)", async () => {
    await actions.advanceOrder("o-1", "cancelled", { code: "out_of_stock", note: "No buns" }, "tap-1");

    assert.equal(last().path, "/owner/orders/o-1/stage");
    assert.deepEqual(last().body, { to_status: "cancelled", reason_code: "out_of_stock", reason: "No buns" });
    assert.equal(last().headers["idempotency-key"], "tap-1");
  });
});

describe("changing the password (S16)", () => {
  it("sends the current and new password to the API with the session", async () => {
    const password = await import("../src/lib/password.ts");
    apiAnswers(() => ({ body: { data: { message: "Your password is changed.", signed_out: 2 } } }));

    const result = await password.changePassword("old-one", "kitchen-open-2026", "kitchen-open-2026");

    assert.equal(result.ok, true);
    assert.match(result.message ?? "", /Your password is changed\. 2 /);
    assert.equal(last().method, "PUT");
    assert.equal(last().path, "/auth/password");
    assert.deepEqual(last().body, { current_password: "old-one", password: "kitchen-open-2026", password_confirmation: "kitchen-open-2026" });
    assert.equal(last().headers.authorization, "Bearer tok-1");
  });
});

import assert from "node:assert/strict";
import { before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";

/**
 * The server actions behind busy mode, adjustments, setup and the public
 * application form (audits G-120, G-131): what each one sends.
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

describe("busy mode", () => {
  it("puts the extra minutes and the duration", async () => {
    assert.deepEqual(await actions.setBusy("b-1", 20, 60), { ok: true, message: null });

    assert.equal(last().method, "PUT");
    assert.equal(last().path, "/owner/branches/b-1/busy");
    assert.deepEqual(last().body, { extra_minutes: 20, for_minutes: 60 });
    assert.ok(revalidated.includes("/hours"));
  });

  it("ends it with a DELETE", async () => {
    await actions.endBusy("b-1");

    assert.equal(last().method, "DELETE");
    assert.equal(last().path, "/owner/branches/b-1/busy");
  });
});

describe("adjustments", () => {
  it("sends the line, quantity and reason once, with a key", async () => {
    await actions.adjustOrder("o-1", "l-1", 2, "item_unavailable", "  ", "key-1");

    assert.equal(last().path, "/owner/orders/o-1/adjustments");
    assert.deepEqual(last().body, { order_item_id: "l-1", quantity: 2, reason: "item_unavailable" });
    assert.equal(last().headers["idempotency-key"], "key-1");
  });

  it("hands back the API's reason when it refuses", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Check.", { quantity: ["This would remove everything. Cancel the order instead."] }));

    const result = await actions.adjustOrder("o-1", "l-1", 2, "item_unavailable", "");

    assert.deepEqual(result, {
      ok: false,
      message: "This would remove everything. Cancel the order instead.",
      fields: { quantity: ["This would remove everything. Cancel the order instead."] },
    });
  });
});

describe("setup", () => {
  it("adds a branch to the restaurant", async () => {
    await actions.addBranch("r-1", { name: "Gombe", address: "12 Av.", city: "Kinshasa", lat: -4.3, lng: 15.3 }, "key-2");

    assert.equal(last().path, "/owner/restaurants/r-1/branches");
    assert.equal(last().headers["idempotency-key"], "key-2");
  });

  it("asks to go live", async () => {
    await actions.submitSetup("r-1");

    assert.equal(last().path, "/owner/restaurants/r-1/setup/submit");
  });
});

describe("the public application", () => {
  it("is sent without anyone's session", async () => {
    await actions.applyToJoin({
      restaurant_name: "Mama's Kitchen",
      contact_name: "Didier",
      email: "didier@mama.test",
      phone: "+243850000111",
      city: "Kinshasa",
      address: "12 Av.",
    });

    assert.equal(last().path, "/restaurant-applications");
    assert.equal(last().headers.authorization, undefined);
  });
});

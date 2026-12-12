import assert from "node:assert/strict";
import { before, beforeEach, describe, it } from "node:test";

import { apiCalls, cookieJar, resetNext, revalidated } from "./support/next.ts";

/**
 * The Compliance page's server actions (close-out A5): what each sends to
 * the API, and what it refuses before calling it.
 */
let actions: typeof import("../src/app/(portal)/compliance/actions.ts");

before(async () => {
  actions = await import("../src/app/(portal)/compliance/actions.ts");
});

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_owner_session", { value: "tok-1" });
});

const RESTAURANT = "6f1c2b9e-1111-4222-8333-944455556666";
const last = () => apiCalls[apiCalls.length - 1];

function form(fields: Record<string, string | File>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) data.set(key, value);
  return data;
}

describe("papers", () => {
  it("sends the file as a form with its type and number", async () => {
    const file = new File([new Uint8Array([37, 80, 68, 70])], "rccm.pdf", { type: "application/pdf" });
    const result = await actions.uploadDocument(null, form({ restaurant: RESTAURANT, type: "rccm", file, reference: "CD/KIN/24-B" }));

    assert.equal(result.ok, true);
    assert.equal(last().method, "POST");
    assert.equal(last().path, `/owner/restaurants/${RESTAURANT}/compliance/documents`);
    assert.ok(last().body instanceof FormData);
    assert.equal((last().body as FormData).get("type"), "rccm");
    assert.equal((last().body as FormData).get("reference"), "CD/KIN/24-B");
    assert.deepEqual(revalidated, ["/compliance", "/setup"]);
  });

  it("refuses no file, a file over 5 MB, or an unknown type, without calling the API", async () => {
    const big = new File([new Uint8Array(5 * 1024 * 1024 + 1)], "big.pdf", { type: "application/pdf" });

    assert.equal((await actions.uploadDocument(null, form({ restaurant: RESTAURANT, type: "rccm" }))).ok, false);
    assert.equal((await actions.uploadDocument(null, form({ restaurant: RESTAURANT, type: "rccm", file: big }))).ok, false);
    assert.equal((await actions.uploadDocument(null, form({ restaurant: RESTAURANT, type: "passport", file: big }))).ok, false);
    assert.equal(apiCalls.length, 0);
  });
});

describe("contract", () => {
  it("accepts the version shown, only once the box is ticked", async () => {
    assert.equal((await actions.acceptContract(null, form({ restaurant: RESTAURANT, version: "2026-12" }))).ok, false);
    assert.equal(apiCalls.length, 0);

    await actions.acceptContract(null, form({ restaurant: RESTAURANT, version: "2026-12", read: "on" }));
    assert.equal(last().path, `/owner/restaurants/${RESTAURANT}/compliance/contract/accept`);
    assert.deepEqual(last().body, { version: "2026-12" });
  });
});

describe("payout account", () => {
  it("sends mobile money or bank details, with a duplicate-protection key", async () => {
    await actions.submitPayoutAccount(null, form({
      restaurant: RESTAURANT, method: "mobile_money", network: "orange_money", phone: "+243899000452", holder_name: "Chez Maman",
    }));
    assert.deepEqual(last().body, { method: "mobile_money", network: "orange_money", phone: "+243899000452", holder_name: "Chez Maman" });
    assert.ok(last().headers["idempotency-key"]);

    await actions.submitPayoutAccount(null, form({
      restaurant: RESTAURANT, method: "bank", bank_name: "Rawbank", account_number: "0501", holder_name: "Chez Maman",
    }));
    assert.deepEqual(last().body, { method: "bank", bank_name: "Rawbank", account_number: "0501", holder_name: "Chez Maman" });
  });

  it("needs the holder's name", async () => {
    assert.equal((await actions.submitPayoutAccount(null, form({ restaurant: RESTAURANT, method: "bank" }))).ok, false);
    assert.equal(apiCalls.length, 0);
  });
});

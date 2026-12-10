import assert from "node:assert/strict";
import { before, beforeEach, describe, it } from "node:test";

import { apiAnswers, apiCalls, apiError, cookieJar, resetNext, revalidated } from "./support/next.ts";

/**
 * Two-step sign-in switched on and off from the account page (tracker G-69),
 * through the API's own endpoints.
 */
let startTwoFactor: typeof import("../src/lib/two-factor-actions.ts").startTwoFactor;
let confirmTwoFactor: typeof import("../src/lib/two-factor-actions.ts").confirmTwoFactor;
let disableTwoFactor: typeof import("../src/lib/two-factor-actions.ts").disableTwoFactor;

before(async () => {
  ({ startTwoFactor, confirmTwoFactor, disableTwoFactor } = await import("../src/lib/two-factor-actions.ts"));
});

function form(fields: Record<string, string>): FormData {
  const data = new FormData();
  for (const [key, value] of Object.entries(fields)) data.set(key, value);
  return data;
}

const URI = "otpauth://totp/TastyLife:didier%40example.cd?secret=JBSWY3DPEHPK3PXP&issuer=TastyLife";

beforeEach(() => {
  resetNext();
  cookieJar.set("tastylife_owner_session", { value: "tok-1" });
});

describe("turning two-step sign-in on", () => {
  it("sends the password, as the signed-in person, and draws the QR code on our server", async () => {
    apiAnswers(() => ({ status: 201, body: { data: { secret: "JBSWY3DPEHPK3PXP", otpauth_uri: URI } } }));

    const state = await startTwoFactor({ error: null }, form({ password: "pw" }));

    assert.equal(apiCalls.length, 1, "nothing else is called: no outside QR service");
    assert.equal(apiCalls[0].method, "POST");
    assert.equal(apiCalls[0].path, "/auth/two-factor");
    assert.deepEqual(apiCalls[0].body, { password: "pw" });
    assert.equal(apiCalls[0].headers.authorization, "Bearer tok-1");

    assert.equal(state.error, null);
    assert.equal(state.secret, "JBSWY3DPEHPK3PXP");
    assert.equal(state.uri, URI);
    assert.match(state.qrSvg ?? "", /^<svg[\s\S]*<\/svg>\s*$/);
  });

  it("shows the API's reason when the password is wrong", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Invalid.", { password: ["That password is not correct."] }));

    const state = await startTwoFactor({ error: null }, form({ password: "nope" }));

    assert.equal(state.error, "That password is not correct.");
    assert.equal(state.secret, undefined);
  });

  it("confirms with the first code and hands back the recovery codes once, without the secret", async () => {
    apiAnswers(() => ({ body: { data: { enabled: true, recovery_codes: ["aaaa-bbbb", "cccc-dddd"] } } }));

    const state = await confirmTwoFactor(
      { error: null, secret: "JBSWY3DPEHPK3PXP", uri: URI },
      form({ code: " 123456 " }),
    );

    assert.equal(apiCalls[0].path, "/auth/two-factor/confirm");
    assert.deepEqual(apiCalls[0].body, { code: "123456" });
    assert.deepEqual(state.recoveryCodes, ["aaaa-bbbb", "cccc-dddd"]);
    assert.equal(state.secret, undefined);
    assert.ok(revalidated.includes("/account"));
  });

  it("keeps the setup on screen when the code is wrong", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Invalid.", { code: ["That code is not right."] }));

    const state = await confirmTwoFactor({ error: null, secret: "JBSWY3DPEHPK3PXP", uri: URI }, form({ code: "000000" }));

    assert.equal(state.error, "That code is not right.");
    assert.equal(state.secret, "JBSWY3DPEHPK3PXP");
  });
});

describe("turning it off", () => {
  it("needs the password and a code", async () => {
    apiAnswers(() => ({ status: 200, body: { data: null } }));

    const state = await disableTwoFactor({ error: null }, form({ password: "pw", code: " 654321 " }));

    assert.equal(apiCalls[0].method, "DELETE");
    assert.equal(apiCalls[0].path, "/auth/two-factor");
    assert.deepEqual(apiCalls[0].body, { password: "pw", code: "654321" });
    assert.equal(state.off, true);
    assert.equal(state.error, null);
  });

  it("stays on when the API refuses", async () => {
    apiAnswers(() => apiError(422, "VALIDATION_FAILED", "Invalid.", { code: ["That code is not right."] }));

    const state = await disableTwoFactor({ error: null }, form({ password: "pw", code: "1" }));

    assert.equal(state.off, undefined);
    assert.equal(state.error, "That code is not right.");
  });
});

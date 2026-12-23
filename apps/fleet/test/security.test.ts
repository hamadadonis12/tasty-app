import assert from "node:assert/strict";
import { describe, it } from "node:test";

import { ApiError } from "../src/lib/errors.ts";
import { proofMatches, signoutProof, signoutUrl } from "../src/lib/signout-proof.ts";

describe("sign-out proof (another site cannot end a session)", () => {
  it("is tied to the session token", () => {
    assert.notEqual(signoutProof("tok-a"), signoutProof("tok-b"));
    assert.equal(signoutProof("tok-a"), signoutProof("tok-a"));
    assert.match(signoutProof("tok-a"), /^[0-9a-f]{32}$/);
  });

  it("is only accepted for the token it was made from", () => {
    assert.equal(proofMatches(signoutProof("tok-a"), "tok-a"), true);
    assert.equal(proofMatches(signoutProof("tok-b"), "tok-a"), false);
    assert.equal(proofMatches(null, "tok-a"), false);
    assert.equal(proofMatches("short", "tok-a"), false);
  });

  it("is left off when there is no token", () => {
    assert.equal(signoutUrl("expired", undefined), "/signout?reason=expired");
    assert.equal(signoutUrl("denied", "tok-a"), `/signout?reason=denied&proof=${signoutProof("tok-a")}`);
  });
});

describe("API errors", () => {
  it("only an ended session sends the person to sign in again", () => {
    for (const code of ["UNAUTHENTICATED", "SESSION_EXPIRED", "ACCOUNT_SUSPENDED"] as const) {
      assert.equal(new ApiError(code, "x", 401).endsSession, true);
    }
    assert.equal(new ApiError("FORBIDDEN", "x", 403).endsSession, false);
    assert.equal(new ApiError("VALIDATION_FAILED", "x", 422).endsSession, false);
  });

  it("gives a form its field messages, never the list of missing steps", () => {
    const error = new ApiError("VALIDATION_FAILED", "x", 422, {
      phone: ["Enter a phone number.", 3],
      missing: ["branch"],
      note: "not a list",
    });
    assert.deepEqual(error.fieldErrors, { phone: ["Enter a phone number."] });
  });
});

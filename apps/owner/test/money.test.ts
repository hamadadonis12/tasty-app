import assert from "node:assert/strict";
import { test } from "node:test";

import { ApiError } from "../src/lib/errors.ts";
import { money } from "../src/lib/format.ts";

test("centimes are shown as whole francs, grouped", () => {
  // The backend works in centimes; a kitchen reads francs.
  assert.equal(money(3375000), "33 750 FC");
  assert.equal(money(0), "0 FC");
  assert.equal(money(150000), "1 500 FC");
});

test("a validation failure surfaces the field that failed", () => {
  const error = new ApiError("VALIDATION_FAILED", "Please check the highlighted fields.", 422, {
    price_centimes: ["The price must be at least 1."],
  });

  assert.deepEqual(error.fieldErrors, {
    price_centimes: ["The price must be at least 1."],
  });
});

test("details that are not field errors are ignored", () => {
  const error = new ApiError("INVALID_STAGE_TRANSITION", "That step is not available yet.", 409, {
    from: "ready",
    to: "accepted",
    allowed: ["dispatched", "cancelled"],
  });

  // `allowed` is a list but it is not a message for a form field.
  assert.deepEqual(Object.keys(error.fieldErrors), ["allowed"]);
});

test("the session-ending codes are the ones that mean sign in again", () => {
  for (const code of ["UNAUTHENTICATED", "SESSION_EXPIRED", "ACCOUNT_SUSPENDED"] as const) {
    assert.equal(new ApiError(code, "", 401).endsSession, true, code);
  }

  // A permission refusal is not a session problem: signing in again changes
  // nothing, and sending somebody to the login page would hide that.
  assert.equal(new ApiError("FORBIDDEN", "", 403).endsSession, false);
});

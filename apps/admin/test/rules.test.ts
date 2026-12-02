import assert from "node:assert/strict";
import { describe, it } from "node:test";

import {
  canIntervene,
  isFinished,
  kycAllowedNext,
  kycNeedsReason,
  promotionMoves,
  stageTone,
  statusNeedsReason,
} from "../src/lib/rules.ts";

/**
 * The rules that decide what this console will offer.
 *
 * Each one mirrors something the backend enforces. They are tested here
 * because the cost of them drifting is specific: an operator shown a button
 * that always fails, or - worse - not shown one that would have worked while a
 * delivery sat stuck.
 */
describe("intervening in a delivery", () => {
  it("is possible while it is still happening", () => {
    for (const stage of ["offerPending", "assigned", "toRestaurant", "pickedUp", "arrived"]) {
      assert.equal(canIntervene(stage), true, stage);
    }
  });

  it("is over once the delivery is", () => {
    for (const stage of ["delivered", "cancelled", "reassigned"]) {
      assert.equal(isFinished(stage), true, stage);
      // Cancelling a delivered delivery would be a second, contradictory
      // record of what happened rather than a correction of it.
      assert.equal(canIntervene(stage), false, stage);
    }
  });
});

describe("promotion states", () => {
  it("offers pause and stop while one is running", () => {
    assert.deepEqual(
      promotionMoves("active").map((move) => move.value),
      ["paused", "stopped"],
    );
  });

  it("offers resume once it is paused", () => {
    assert.ok(promotionMoves("paused").some((move) => move.value === "active"));
  });

  it("offers nothing once it has stopped or expired", () => {
    // The backend will not resume either, and a button that always fails
    // teaches an operator that the buttons here are decorative.
    assert.deepEqual(promotionMoves("stopped"), []);
    assert.deepEqual(promotionMoves("expired"), []);
  });

  it("offers nothing for a state it does not recognise", () => {
    assert.deepEqual(promotionMoves("something-new"), []);
  });
});

describe("when a reason is required", () => {
  it("is not required to approve a driver", () => {
    assert.equal(kycNeedsReason("approved"), false);
  });

  it("is required for every other decision", () => {
    for (const decision of ["rejected", "suspended", "pending"]) {
      // The driver is told what it says, and the backend refuses it empty.
      assert.equal(kycNeedsReason(decision), true, decision);
    }
  });

  it("is not required to activate a restaurant, but is to suspend one", () => {
    assert.equal(statusNeedsReason("active"), false);
    assert.equal(statusNeedsReason("suspended"), true);
    assert.equal(statusNeedsReason("pending"), true);
  });
});

describe("how a stage reads in a list", () => {
  it("separates finished, failed and in-progress", () => {
    assert.equal(stageTone("delivered"), "good");
    assert.equal(stageTone("cancelled"), "bad");
    assert.equal(stageTone("reassigned"), "bad");
    assert.equal(stageTone("offerPending"), "warn");
    assert.equal(stageTone("toCustomer"), "info");
  });
});

describe("driver ID decisions (G-157)", () => {
  it("never approves a rejected driver straight away", () => {
    assert.deepEqual(kycAllowedNext("rejected"), ["pending"]);
    assert.ok(kycAllowedNext("pending").includes("approved"));
    assert.ok(!kycAllowedNext("approved").includes("approved"));
  });
});

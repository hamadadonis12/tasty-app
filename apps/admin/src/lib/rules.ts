/**
 * The console's small set of decisions about what it will offer.
 *
 * Pulled out of the components that render them so they can be tested without
 * a server: each one encodes a rule the backend also enforces, and the point
 * of keeping them in step is that an operator is never shown a button that
 * will be refused.
 */

import type { DeliveryStage, PromotionState } from "./types";

/** Stages where nothing further will happen on its own. */
export const FINISHED_STAGES: DeliveryStage[] = ["delivered", "cancelled", "reassigned"];

export function isFinished(stage: string): boolean {
  return (FINISHED_STAGES as string[]).includes(stage);
}

/**
 * Whether an administrator can still intervene.
 *
 * Cancelling a delivered delivery is not a correction, it is a second,
 * contradictory record of what happened - so the page offers nothing once the
 * delivery is over.
 */
export function canIntervene(stage: string): boolean {
  return !isFinished(stage);
}

export type StateChange = {
  value: PromotionState;
  label: "move.pause" | "move.stop" | "move.resume" | "move.activate";
};

/**
 * The promotion states reachable from the current one.
 *
 * Stopped and expired are ends: the backend will not resume either, and
 * offering a Resume button that always fails teaches an operator that the
 * buttons here are decorative.
 */
export function promotionMoves(current: string): StateChange[] {
  switch (current) {
    case "active":
      return [
        { value: "paused", label: "move.pause" },
        { value: "stopped", label: "move.stop" },
      ];
    case "paused":
      return [
        { value: "active", label: "move.resume" },
        { value: "stopped", label: "move.stop" },
      ];
    case "scheduled":
      return [{ value: "stopped", label: "move.stop" }];
    case "draft":
      return [{ value: "active", label: "move.activate" }];
    default:
      return [];
  }
}

/**
 * Whether a decision needs a written reason before it is worth sending.
 *
 * Approving somebody needs no explanation; everything else is something the
 * person on the other end has to be told, and the backend refuses it without
 * one. Checking here saves a round trip and says so in the form.
 */
/**
 * The decisions the API accepts from each status (audit G-157). A rejected
 * driver goes back to checking first; they are never approved straight away.
 */
export function kycAllowedNext(current: string): string[] {
  switch (current) {
    case "pending":
      return ["approved", "rejected", "suspended"];
    case "approved":
      return ["suspended", "rejected"];
    case "suspended":
      return ["approved", "rejected"];
    case "rejected":
      return ["pending"];
    default:
      return [];
  }
}

export function kycNeedsReason(decision: string): boolean {
  return decision !== "approved";
}

export function statusNeedsReason(status: string): boolean {
  return status !== "active";
}

/** The visual weight a stage should carry in a list. */
export function stageTone(stage: string): "good" | "bad" | "warn" | "info" {
  if (stage === "delivered") return "good";
  if (stage === "cancelled" || stage === "reassigned") return "bad";
  if (stage === "offerPending") return "warn";
  return "info";
}

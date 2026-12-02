import type { Restaurant } from "./types";

export type BranchChoice = { id: string; name: string; isAll: boolean };

/**
 * Decide which branch the portal is pointed at.
 *
 * Pure, so the rule can be tested without a request: a saved branch is only
 * honoured if this owner still has it. A branch that was closed, reassigned or
 * never theirs falls back to their first real one, rather than leaving the
 * portal aimed at something the backend will refuse on every page.
 */
export function pickBranch(restaurants: Restaurant[], saved: string | undefined): BranchChoice {
  const branches = restaurants.flatMap((restaurant) => restaurant.branches);

  // "All branches" is only meaningful when there is more than one.
  if (saved === "all" && branches.length > 1) {
    return { id: "all", name: "All branches", isAll: true };
  }

  const match = branches.find((branch) => branch.id === saved);

  if (match) return { id: match.id, name: match.name, isAll: false };

  const first = branches[0];

  if (!first) return { id: "", name: "No branches", isAll: false };

  return { id: first.id, name: first.name, isAll: false };
}

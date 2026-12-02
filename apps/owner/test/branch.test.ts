import assert from "node:assert/strict";
import { test } from "node:test";

import { pickBranch } from "../src/lib/branch.ts";
import type { Restaurant } from "../src/lib/types.ts";

function restaurant(name: string, branches: { id: string; name: string }[]): Restaurant {
  return {
    id: `r-${name}`,
    name,
    slug: name.toLowerCase(),
    description: null,
    status: "active",
    is_orderable: true,
    branches: branches.map((branch) => ({
      id: branch.id,
      name: branch.name,
      address: "",
      status: "active",
      timezone: "Africa/Kinshasa",
      preparation_minutes: 20,
      h3_cell: "",
      is_open: true,
      next_opening_at: null,
      live_order_count: null,
    })),
  };
}

const owned = [
  restaurant("Burger Lab", [
    { id: "branch-gombe", name: "Gombe" },
    { id: "branch-limete", name: "Limete" },
  ]),
];

test("a saved branch the owner still has is honoured", () => {
  assert.deepEqual(pickBranch(owned, "branch-limete"), {
    id: "branch-limete",
    name: "Limete",
    isAll: false,
  });
});

test("a saved branch that is not theirs falls back to their first", () => {
  // Closed, reassigned, or someone else's. Either way the portal must not sit
  // pointed at something the backend refuses on every page.
  assert.deepEqual(pickBranch(owned, "branch-belonging-to-another-owner"), {
    id: "branch-gombe",
    name: "Gombe",
    isAll: false,
  });
});

test("no saved branch picks the first one", () => {
  assert.equal(pickBranch(owned, undefined).id, "branch-gombe");
});

test("all branches is offered when there is more than one", () => {
  assert.deepEqual(pickBranch(owned, "all"), {
    id: "all",
    name: "All branches",
    isAll: true,
  });
});

test("all branches collapses to the only branch when there is one", () => {
  const single = [restaurant("Solo", [{ id: "branch-only", name: "Only" }])];

  // A combined view of one branch is just that branch, and offering it would
  // hide the edit controls for no reason.
  assert.deepEqual(pickBranch(single, "all"), {
    id: "branch-only",
    name: "Only",
    isAll: false,
  });
});

test("an owner with no branches gets an empty choice rather than a crash", () => {
  assert.deepEqual(pickBranch([restaurant("Empty", [])], "anything"), {
    id: "",
    name: "No branches",
    isAll: false,
  });
});

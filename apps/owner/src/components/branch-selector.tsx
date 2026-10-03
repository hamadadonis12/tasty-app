"use client";

import { useState, useTransition } from "react";

import { switchBranch } from "@/lib/actions";

type BranchOption = {
  id: string;
  name: string;
  restaurant: string;
  is_open: boolean;
};

/**
 * Which branch this portal is pointed at.
 *
 * "All branches" is offered only when there is more than one, and it is a
 * read-only view: every page below hides its edit controls in that mode,
 * because an edit there would have to choose a branch on the owner's behalf
 * and the choice would be invisible.
 *
 * Switching warns first when the page has unsaved work. The warning is driven
 * by a data attribute any page can set, so a form does not have to know the
 * selector exists.
 */
export function BranchSelector({
  branches,
  selected,
}: {
  branches: BranchOption[];
  selected: string;
}) {
  const [pending, startTransition] = useTransition();
  const [value, setValue] = useState(selected);

  function change(next: string) {
    const unsaved = document.querySelector("[data-unsaved='true']");

    if (
      unsaved &&
      !window.confirm("You have unsaved changes on this page. Switch branch and lose them?")
    ) {
      return;
    }

    setValue(next);
    startTransition(() => switchBranch(next));
  }

  return (
    <label className="flex items-center gap-2 text-sm">
      <span className="sr-only">Branch</span>
      <select
        value={value}
        disabled={pending}
        onChange={(event) => change(event.target.value)}
        className="min-h-11 rounded-xl border border-black/15 bg-white px-3 py-2 text-sm disabled:opacity-60"
      >
        {branches.map((branch) => (
          <option key={branch.id} value={branch.id}>
            {branch.restaurant} · {branch.name}
            {branch.is_open ? "" : " (closed)"}
          </option>
        ))}
        {branches.length > 1 && <option value="all">All branches (read-only)</option>}
      </select>
      {pending && <span className="text-xs text-black/50">Switching…</span>}
    </label>
  );
}

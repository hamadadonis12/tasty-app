"use client";

import { useState, useTransition } from "react";

import { switchBranch } from "@/lib/actions";
import { useT } from "@/components/i18n-provider";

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
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [value, setValue] = useState(selected);

  function change(next: string) {
    const unsaved = document.querySelector("[data-unsaved='true']");

    if (
      unsaved &&
      !window.confirm(t("branch.unsavedConfirm"))
    ) {
      return;
    }

    setValue(next);
    startTransition(() => switchBranch(next));
  }

  // On a phone the picker shares the top bar with three buttons. With one
  // restaurant its name in front of every branch only pushed the branch
  // name out of sight (staging report, item 18).
  const oneRestaurant = new Set(branches.map((branch) => branch.restaurant)).size <= 1;

  return (
    <label className="flex min-w-0 flex-1 items-center gap-2 text-sm">
      <span className="sr-only">{t("branch.label")}</span>
      <select
        value={value}
        disabled={pending}
        onChange={(event) => change(event.target.value)}
        className="min-h-11 w-full min-w-0 rounded-lg border bg-surface px-3 py-2 text-sm font-medium disabled:opacity-60 sm:max-w-xs"
      >
        {branches.map((branch) => (
          <option key={branch.id} value={branch.id}>
            {oneRestaurant ? branch.name : `${branch.restaurant} · ${branch.name}`}
            {branch.is_open ? "" : t("branch.closedSuffix")}
          </option>
        ))}
        {branches.length > 1 && <option value="all">{t("branch.all")}</option>}
      </select>
      {pending && <span className="text-xs text-black/65">{t("branch.switching")}</span>}
    </label>
  );
}

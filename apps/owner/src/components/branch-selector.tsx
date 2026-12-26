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
  rail = false,
}: {
  branches: BranchOption[];
  selected: string;
  /** Under the restaurant's name in the dark side bar (portal redesign). */
  rail?: boolean;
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
    <label className={`relative flex min-w-0 shrink items-center ${rail ? "text-[11px]" : "text-sm"}`}>
      <span className="sr-only">{t("branch.label")}</span>
      <select
        value={value}
        disabled={pending}
        onChange={(event) => change(event.target.value)}
        // A quiet select: the branch name and a chevron, no box until hovered.
        className={
          rail
            ? "w-full min-w-0 appearance-none truncate border-0 bg-transparent py-0.5 pl-0 pr-5 text-[11px] text-[#8c847b] hover:text-snow disabled:opacity-60 [&>option]:text-[#141414]"
            : "min-h-10 w-full min-w-0 max-w-[11rem] [field-sizing:content] appearance-none truncate rounded-control border border-transparent bg-transparent py-2 pl-2 pr-8 text-[0.9375rem] font-medium text-ink hover:border-line-strong disabled:opacity-60 sm:max-w-[16rem]"
        }
      >
        {branches.map((branch) => (
          <option key={branch.id} value={branch.id}>
            {oneRestaurant ? branch.name : `${branch.restaurant} · ${branch.name}`}
            {branch.is_open ? "" : t("branch.closedSuffix")}
          </option>
        ))}
        {branches.length > 1 && <option value="all">{t("branch.all")}</option>}
      </select>
      <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className={`pointer-events-none absolute ${rail ? "right-0 h-3 w-3 text-[#8c847b]" : "right-2 text-ink-subtle"}`}>
        <path d="M6 9l6 6 6-6" />
      </svg>
      {pending && <span className="ml-2 whitespace-nowrap text-xs text-ink-subtle">{t("branch.switching")}</span>}
    </label>
  );
}

"use client";

import { useTransition } from "react";

import { signOut } from "@/lib/session";
import { useT } from "@/components/i18n-provider";

export function SignOutButton() {
  const t = useT();
  const [pending, startTransition] = useTransition();

  return (
    <button
      type="button"
      disabled={pending}
      onClick={() => {
        if (!window.confirm(t("signOut.confirm"))) return;
        startTransition(() => {
          void signOut();
        });
      }}
      className="min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm font-medium disabled:opacity-60"
    >
      {pending ? t("signOut.pending") : t("signOut.button")}
    </button>
  );
}

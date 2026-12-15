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
      className="flex min-h-10 w-full items-center gap-3 rounded-control px-2 text-left text-sm font-medium text-danger hover:bg-danger-soft disabled:opacity-60"
    >
      {pending ? t("signOut.pending") : t("signOut.button")}
    </button>
  );
}

"use client";

import { useTransition } from "react";

import { signOut } from "@/lib/session";

export function SignOutButton() {
  const [pending, startTransition] = useTransition();

  return (
    <button
      type="button"
      disabled={pending}
      onClick={() => {
        if (!window.confirm("Sign out of the restaurant portal?")) return;
        startTransition(() => {
          void signOut();
        });
      }}
      className="min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm font-medium disabled:opacity-60"
    >
      {pending ? "Signing out…" : "Sign out"}
    </button>
  );
}

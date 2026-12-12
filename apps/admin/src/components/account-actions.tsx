"use client";

import { useActionState, useState } from "react";

import { accountAction, createAdministrator } from "@/lib/actions";
import { ConfirmSubmit } from "@/components/confirm-submit";
import { ErrorPanel } from "./ui";
import { useT } from "@/components/i18n-provider";
import type { MessageKey } from "@/lib/i18n/translate";

const ACTIONS = ["suspend", "reinstate", "signout", "reset2fa"] as const;

/** One account's controls (audit NF-006). Every action needs a reason. */
export function AccountActions({ userId, suspended }: { userId: string; suspended: boolean }) {
  const t = useT();
  const [state, submit, pending] = useActionState(accountAction, null);
  const [action, setAction] = useState<(typeof ACTIONS)[number]>(suspended ? "reinstate" : "signout");

  return (
    <form action={submit} className="mt-2 flex flex-wrap items-end gap-2 text-sm">
      <input type="hidden" name="user" value={userId} />
      <select
        name="action"
        value={action}
        onChange={(event) => setAction(event.target.value as (typeof ACTIONS)[number])}
        className="rounded-xl border border-black/15 bg-surface px-2 py-1.5"
      >
        {ACTIONS.filter((a) => (suspended ? a !== "suspend" : a !== "reinstate")).map((a) => (
          <option key={a} value={a}>
            {t(`accounts.action.${a}` as MessageKey)}
          </option>
        ))}
      </select>
      <input
        name="reason"
        required
        minLength={3}
        placeholder={t("src_c_delivery_controls.recorded_in_the_audit_trail")}
        className="min-w-48 flex-1 rounded-xl border border-black/15 bg-surface px-3 py-1.5"
      />
      <ConfirmSubmit
        label={t(`accounts.action.${action}` as MessageKey)}
        pendingLabel={t("src_c_delivery_controls.working")}
        pending={pending}
        className={`rounded-xl px-3 py-1.5 font-semibold ${action === "suspend" ? "bg-red-700 text-white" : "bg-primary text-on-primary"}`}
      />
      {state && !state.ok && <ErrorPanel title={t("accounts.failed")} detail={state.message} />}
      {state?.ok && (
        <p role="status" className="w-full text-emerald-800">
          {state.message}
        </p>
      )}
    </form>
  );
}

export function AdministratorInvite() {
  const t = useT();
  const [state, submit, pending] = useActionState(createAdministrator, null);

  return (
    <form action={submit} className="flex flex-wrap items-end gap-2 text-sm">
      <input name="name" required placeholder={t("accounts.name")} className="rounded-xl border border-black/15 bg-surface px-3 py-1.5" />
      <input name="email" type="email" required placeholder={t("src_c_owner_invite.email")} className="rounded-xl border border-black/15 bg-surface px-3 py-1.5" />
      <ConfirmSubmit
        label={t("accounts.addAdmin")}
        pendingLabel={t("src_c_delivery_controls.working")}
        pending={pending}
        className="rounded-xl bg-primary px-3 py-1.5 font-semibold text-on-primary"
      />
      {state && <p className={`w-full ${state.ok ? "text-emerald-800" : "text-red-800"}`}>{state.message}</p>}
    </form>
  );
}

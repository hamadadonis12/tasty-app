"use client";

import { useActionState, useState, useTransition } from "react";

import { useT } from "@/components/i18n-provider";
import { PushResults } from "@/components/push-results";
import { sendTestPush, testPushResults } from "@/lib/push-actions";
import type { PushResultRow } from "@/lib/push-types";

/**
 * "Send a test notification" (Push health page): to one customer or driver,
 * found by phone number or email. Says at once whether the push left the
 * server; what each phone made of it follows under "Check again".
 */
export function PushTestForm() {
  const t = useT();
  const [state, submit, pending] = useActionState(sendTestPush, null);
  const [later, setLater] = useState<{ id: string; rows: PushResultRow[] } | null>(null);
  const [checking, startChecking] = useTransition();
  const rows = later !== null && later.id === state?.notificationId ? later.rows : (state?.results ?? []);

  return (
    <div className="grid gap-3">
      <form action={submit} className="flex flex-wrap items-end gap-2 text-sm">
        <label className="flex flex-col text-xs">
          <span className="text-black/65">{t("push.test.app")}</span>
          <select name="app" defaultValue="customer" className="rounded-lg border px-2 py-1.5 text-sm">
            <option value="customer">{t("push.app.customer")}</option>
            <option value="driver">{t("push.app.driver")}</option>
          </select>
        </label>
        <label className="flex min-w-64 flex-col text-xs">
          <span className="text-black/65">{t("push.test.who")}</span>
          <input name="who" required placeholder="+243 81 000 0000" className="rounded-lg border px-2 py-1.5 text-sm" />
        </label>
        <button type="submit" disabled={pending} className="rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-on-primary disabled:opacity-60">
          {pending ? t("messages.sending") : t("push.test.send")}
        </button>
        {state && (
          <p role="status" className={state.ok ? "basis-full text-xs text-emerald-800" : "basis-full text-xs text-red-800"}>
            {state.message}
          </p>
        )}
      </form>
      {state?.notificationId && (
        <div className="grid gap-2">
          <PushResults rows={rows} />
          <button
            type="button"
            disabled={checking}
            onClick={() => {
              const id = state.notificationId!;
              startChecking(async () => setLater({ id, rows: await testPushResults(id) }));
            }}
            className="w-fit rounded-lg border border-black/20 bg-surface px-3 py-1.5 text-xs font-medium disabled:opacity-60"
          >
            {checking ? t("push.test.checking") : t("push.test.checkAgain")}
          </button>
          <p className="text-xs text-black/60">{t("push.test.resultsFollow")}</p>
        </div>
      )}
    </div>
  );
}

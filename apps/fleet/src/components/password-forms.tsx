"use client";

import Link from "next/link";
import { useActionState, useEffect } from "react";

import { requestReset, setPassword, type PasswordState } from "@/lib/password";
import { useT } from "./i18n";

/** Clears the link's one-time token from the address bar and history (NF-133). */
export function ForgetLinkAddress() {
  useEffect(() => {
    if (window.location.search !== "") window.history.replaceState(null, "", window.location.pathname);
  }, []);
  return null;
}

export function ForgotForm() {
  const t = useT();
  const [state, action, pending] = useActionState<PasswordState, FormData>(requestReset, { error: null, done: null });

  return (
    <div className="flex flex-col gap-5">
      {state.done ? (
        <p role="status" className="notice notice-ok m-0">
          {state.done}
        </p>
      ) : (
        <form action={action} className="flex flex-col gap-5">
          <label className="field">
            {t("forgot.email")}
            <input name="email" type="email" className="input h-12" autoComplete="username" required />
          </label>
          {state.error && (
            <p role="alert" className="notice notice-error m-0">
              {state.error}
            </p>
          )}
          <button type="submit" className="btn btn-primary h-12" disabled={pending}>
            {pending ? t("forgot.pending") : t("forgot.submit")}
          </button>
        </form>
      )}
      <Link href="/login" className="text-[13px] text-ink-2 underline-offset-2 hover:underline">
        {t("forgot.back")}
      </Link>
    </div>
  );
}

export function SetPasswordForm({ token, email }: { token: string; email: string }) {
  const t = useT();
  const [state, action, pending] = useActionState<PasswordState, FormData>(setPassword, { error: null, done: null });

  if (state.done) {
    return (
      <div className="flex flex-col gap-4">
        <p role="status" className="notice notice-ok m-0">
          {state.done}
        </p>
        <Link href="/login" className="btn btn-primary h-12">
          {t("setPassword.signIn")}
        </Link>
      </div>
    );
  }

  return (
    <form action={action} className="flex flex-col gap-5">
      <input type="hidden" name="token" value={token} />
      <input type="hidden" name="email" value={email} />
      <p className="m-0 text-[14px] text-ink-2">
        {t("setPassword.for")} <span className="font-medium text-strong">{email}</span>
      </p>
      <label className="field">
        {t("setPassword.new")}
        <input name="password" type="password" className="input h-12" autoComplete="new-password" minLength={12} required />
        <span className="text-xs text-ink-3">{t("setPassword.rules")}</span>
      </label>
      <label className="field">
        {t("setPassword.again")}
        <input name="password_confirmation" type="password" className="input h-12" autoComplete="new-password" minLength={12} required />
      </label>
      {state.error && (
        <p role="alert" className="notice notice-error m-0">
          {state.error}
        </p>
      )}
      <button type="submit" className="btn btn-primary h-12" disabled={pending}>
        {pending ? t("common.saving") : t("setPassword.submit")}
      </button>
    </form>
  );
}

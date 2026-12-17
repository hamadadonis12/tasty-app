"use client";

import Link from "next/link";
import { useActionState } from "react";

import { answerTwoFactor, signIn, type SignInState } from "@/lib/session";
import { useT } from "./i18n";

export function LoginForm({ notice }: { notice: string | null }) {
  const t = useT();
  const [state, action, pending] = useActionState<SignInState, FormData>(signIn, { error: null });
  const [codeState, codeAction, codePending] = useActionState<SignInState, FormData>(answerTwoFactor, { error: null, needsCode: true });

  if (state.needsCode) {
    return (
      <form action={codeAction} className="flex flex-col gap-5">
        <p className="m-0 text-[14px] leading-relaxed text-ink-2">{t("login.codeIntro")}</p>
        <label className="field">
          {t("login.code")}
          <input name="code" className="input num h-12 text-[18px] tracking-[0.3em]" inputMode="numeric" autoComplete="one-time-code" required autoFocus />
        </label>
        {codeState.error && (
          <p role="alert" className="notice notice-error m-0">
            {codeState.error}
          </p>
        )}
        <button type="submit" className="btn btn-primary h-12 text-[15px]" disabled={codePending}>
          {codePending ? t("login.pending") : t("login.verify")}
        </button>
      </form>
    );
  }

  return (
    <form action={action} className="flex flex-col gap-5">
      {notice && (
        <p role="status" className="notice notice-error m-0">
          {notice}
        </p>
      )}
      <label className="field">
        {t("login.identifier")}
        <input name="identifier" className="input h-12" autoComplete="username" required autoFocus />
      </label>
      <label className="field">
        {t("login.password")}
        <input name="password" type="password" className="input h-12" autoComplete="current-password" required />
      </label>
      {state.error && (
        <p role="alert" className="notice notice-error m-0">
          {state.error}
        </p>
      )}
      <button type="submit" className="btn btn-primary h-12 text-[15px]" disabled={pending}>
        {pending ? t("login.pending") : t("login.submit")}
      </button>
      <Link href="/forgot-password" className="text-[13px] text-ink-2 underline-offset-2 hover:underline">
        {t("login.forgot")}
      </Link>
    </form>
  );
}

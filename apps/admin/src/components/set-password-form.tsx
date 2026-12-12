"use client";

import Link from "next/link";
import { useActionState, useEffect } from "react";

import { setPassword } from "@/lib/password";
import { ErrorPanel } from "./ui";
import { useT } from "@/components/i18n-provider";

/**
 * Takes the link's one-time token (and address) out of the address bar and
 * the browser history as soon as the page has read them, which on a shared
 * kitchen machine anyone can open (audit NF-133) - whether or not the link
 * was complete. The token is then held only by the form's hidden field.
 */
export function ForgetLinkAddress() {
  useEffect(() => {
    if (window.location.search !== "") {
      window.history.replaceState(null, "", window.location.pathname);
    }
  }, []);

  return null;
}

export function SetPasswordForm({ token, email }: { token: string; email: string }) {
  const t = useT();
  const [state, action, pending] = useActionState(setPassword, { error: null, done: null });

  if (state.done) {
    return (
      <div className="mt-8 space-y-4">
        <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">
          {state.done}
        </p>
        <Link
          href="/login"
          className="block w-full rounded-xl bg-primary px-4 py-3 text-center text-base font-semibold text-on-primary"
        >
          {t("src_c_set_password_form.sign_in")}
        </Link>
      </div>
    );
  }

  return (
    <form action={action} className="mt-8 space-y-4">
      <input type="hidden" name="token" value={token} />
      <input type="hidden" name="email" value={email} />

      <p className="text-sm">
        {t("src_c_set_password_form.for")} <span className="font-medium">{email}</span>
      </p>

      <div>
        <label htmlFor="password" className="block text-sm font-medium">
          {t("src_c_set_password_form.new_password")}
        </label>
        <input
          id="password"
          name="password"
          type="password"
          autoComplete="new-password"
          minLength={12}
          required
          className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-3 text-base"
        />
        <p className="mt-1 text-xs text-black/65">{t("src_c_set_password_form.at_least_10_characters_with_letters_and_")}</p>
      </div>

      <div>
        <label htmlFor="password_confirmation" className="block text-sm font-medium">
          {t("src_c_set_password_form.the_same_again")}
        </label>
        <input
          id="password_confirmation"
          name="password_confirmation"
          type="password"
          autoComplete="new-password"
          minLength={12}
          required
          className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-3 text-base"
        />
      </div>

      {state.error && <ErrorPanel title={t("src_c_set_password_form.not_set")} detail={state.error} />}

      <button
        type="submit"
        disabled={pending}
        className="w-full rounded-xl bg-primary px-4 py-3 text-base font-semibold text-on-primary disabled:opacity-60"
      >
        {pending ? t("src_c_restaurant_status.saving") : t("src_c_set_password_form.set_password")}
      </button>
    </form>
  );
}

"use client";

import { useState, useTransition } from "react";

import { changePassword } from "@/lib/password";
import { firstFor, messageLeftOver } from "@/lib/form-errors";
import { ErrorPanel, FieldError } from "@/components/ui";
import { useT } from "@/components/i18n-provider";

/**
 * "Change password" on the Account page (staging report, S16): the current
 * password, then the new one twice. Every other device is signed out; this
 * one stays signed in. Each problem is said beside its box.
 */
export function ChangePasswordForm() {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [current, setCurrent] = useState("");
  const [password, setPassword] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [fields, setFields] = useState<Record<string, string[]>>({});
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);

  const box = "mt-1 min-h-11 w-full rounded-xl border border-black/15 bg-white px-3 text-base";
  const messages = {
    current_password: firstFor(fields, "current_password"),
    password: firstFor(fields, "password"),
    password_confirmation: firstFor(fields, "password_confirmation"),
  };

  return (
    <form
      noValidate
      className="space-y-3 text-sm"
      onSubmit={(event) => {
        event.preventDefault();
        setDone(null);
        setError(null);

        const mine: Record<string, string[]> = {};
        if (current === "") mine.current_password = [t("account.enterCurrent")];
        if (password.length < 12) mine.password = [t("account.passwordShort")];
        else if (password !== confirmation) mine.password_confirmation = [t("setPassword.mismatch")];
        setFields(mine);
        if (Object.keys(mine).length > 0) return;

        startTransition(async () => {
          const result = await changePassword(current, password, confirmation);
          if (result.ok) {
            setDone(result.message);
            setCurrent("");
            setPassword("");
            setConfirmation("");
            return;
          }
          setFields(result.fields ?? {});
          setError(messageLeftOver(result.message, result.fields, ["current_password", "password", "password_confirmation"]));
        });
      }}
    >
      {(
        [
          ["current_password", "account.currentPassword", current, setCurrent, "current-password"],
          ["password", "account.newPassword", password, setPassword, "new-password"],
          ["password_confirmation", "account.repeatPassword", confirmation, setConfirmation, "new-password"],
        ] as const
      ).map(([name, label, value, set, autoComplete]) => (
        <div key={name}>
          <label htmlFor={`change-${name}`} className="block font-medium">
            {t(label)}
          </label>
          <input
            id={`change-${name}`}
            type="password"
            autoComplete={autoComplete}
            value={value}
            maxLength={128}
            aria-invalid={messages[name] ? true : undefined}
            aria-describedby={messages[name] ? `change-${name}-error` : undefined}
            onChange={(event) => set(event.target.value)}
            className={box}
          />
          <FieldError id={`change-${name}-error`} message={messages[name]} />
        </div>
      ))}
      <p className="text-xs text-black/65">{t("account.passwordHint")}</p>
      <button
        type="submit"
        disabled={pending}
        className="min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-60"
      >
        {pending ? t("common.saving") : t("account.changePassword")}
      </button>
      {done && (
        <p role="status" className="text-sm text-emerald-800">
          {done}
        </p>
      )}
      {error && <ErrorPanel title={t("account.changeFailed")} detail={error} />}
    </form>
  );
}

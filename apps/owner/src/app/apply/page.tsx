"use client";

import Link from "next/link";
import { useState, useTransition } from "react";

import { applyToJoin } from "@/lib/actions";
import { ErrorPanel, FieldError } from "@/components/ui";
import { useT } from "@/components/i18n-provider";
import type { MessageKey } from "@/lib/i18n/translate";
import { messageLeftOver } from "@/lib/form-errors";
import { FIELDS, applicationProblems, type Field } from "@/lib/application-form";

/**
 * "Put my restaurant on TastyLife" (audit G-120).
 *
 * Public: no account is needed and none is created. An administrator reviews
 * the application; approving it sends the owner an invitation to this portal.
 */
export default function ApplyPage() {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [sent, setSent] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Partial<Record<Field | "message", string>>>({});
  const [values, setValues] = useState<Record<Field, string>>({
    restaurant_name: "",
    contact_name: "",
    email: "",
    phone: "",
    city: "Kinshasa",
    address: "",
    cuisine: "",
  });
  const [message, setMessage] = useState("");

  if (sent) {
    return (
      <main className="mx-auto flex w-full flex-1 max-w-md flex-col justify-center px-6 py-12">
        <h1 className="text-2xl font-semibold">{t("apply.thanksTitle")}</h1>
        <p className="mt-2 text-sm text-black/65">{t("apply.thanks")}</p>
        <Link href="/login" className="mt-6 text-sm underline">
          {t("apply.backToSignIn")}
        </Link>
      </main>
    );
  }

  return (
    <main className="mx-auto flex w-full flex-1 max-w-md flex-col justify-center px-6 py-12">
      <h1 className="text-2xl font-semibold">{t("apply.title")}</h1>
      <p className="mt-1 text-sm text-black/65">{t("apply.intro")}</p>

      <form
        noValidate
        className="mt-8 space-y-4"
        onSubmit={(event) => {
          event.preventDefault();
          setError(null);
          const problems = applicationProblems(values);
          if (Object.keys(problems).length > 0) {
            setFieldErrors(Object.fromEntries(Object.entries(problems).map(([field, key]) => [field, t(key)])));
            return;
          }
          setFieldErrors({});
          startTransition(async () => {
            const result = await applyToJoin({
              restaurant_name: values.restaurant_name.trim(),
              contact_name: values.contact_name.trim(),
              email: values.email.trim(),
              phone: values.phone.trim(),
              city: values.city.trim(),
              address: values.address.trim(),
              ...(values.cuisine.trim() ? { cuisine: values.cuisine.trim() } : {}),
              ...(message.trim() ? { message: message.trim() } : {}),
            });
            if (result.ok) {
              setSent(true);
              return;
            }
            const fields = result.fields ?? {};
            setFieldErrors(Object.fromEntries(Object.entries(fields).map(([field, messages]) => [field, messages[0]])));
            setError(messageLeftOver(result.message, fields, [...FIELDS.map(([name]) => name), "message"]));
          });
        }}
      >
        {FIELDS.map(([name, label, type, required]) => (
          <div key={name}>
            <label htmlFor={name} className="block text-sm font-medium">
              {t(label as MessageKey)}
            </label>
            <input
              id={name}
              name={name}
              type={type}
              required={required}
              value={values[name]}
              aria-invalid={fieldErrors[name] ? true : undefined}
              aria-describedby={fieldErrors[name] ? `${name}-error` : undefined}
              onChange={(event) => setValues({ ...values, [name]: event.target.value })}
              className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-3 text-base"
            />
            <FieldError id={`${name}-error`} message={fieldErrors[name]} />
          </div>
        ))}

        <div>
          <label htmlFor="message" className="block text-sm font-medium">
            {t("apply.message")}
          </label>
          <textarea
            id="message"
            value={message}
            maxLength={2000}
            aria-invalid={fieldErrors.message ? true : undefined}
            aria-describedby={fieldErrors.message ? "message-error" : undefined}
            onChange={(event) => setMessage(event.target.value)}
            className="mt-1 min-h-24 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-base"
          />
          <FieldError id="message-error" message={fieldErrors.message} />
        </div>

        {Object.keys(fieldErrors).length > 0 && (
          <p role="alert" className="text-sm font-medium text-red-800">
            {t("apply.checkFields", { count: Object.keys(fieldErrors).length })}
          </p>
        )}
        {error && <ErrorPanel title={t("apply.failed")} detail={error} />}

        <button
          type="submit"
          disabled={pending}
          className="w-full rounded-xl bg-primary px-4 py-3 font-semibold text-on-primary disabled:opacity-60"
        >
          {pending ? t("common.working") : t("apply.submit")}
        </button>
      </form>

      <Link href="/login" className="mt-6 text-sm underline">
        {t("apply.backToSignIn")}
      </Link>
    </main>
  );
}

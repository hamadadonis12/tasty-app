"use client";

import Link from "next/link";
import { useActionState } from "react";

import { useT } from "@/components/i18n-provider";
import { ErrorPanel } from "@/components/ui";
import { confirmTwoFactor, disableTwoFactor, startTwoFactor, type SetupState } from "@/lib/two-factor-actions";

const input = "mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-3 text-base";
const primary = "rounded-xl bg-primary px-4 py-3 text-base font-semibold text-on-primary disabled:opacity-60";

/**
 * Turning two-factor on: a secret, a first code, then the recovery codes -
 * shown here once and never again.
 */
export function TwoFactorSetup() {
  const t = useT();
  const [started, start, starting] = useActionState(startTwoFactor, { error: null } as SetupState);
  const [confirmed, confirm, confirming] = useActionState(confirmTwoFactor, { error: null } as SetupState);

  if (confirmed.recoveryCodes) {
    return (
      <div className="space-y-3">
        <p className="font-medium">{t("security.nowOn")}</p>
        <p className="text-sm text-black/70">{t("security.recoveryHint")}</p>
        <ul className="grid grid-cols-2 gap-2 rounded-xl bg-black/5 p-3 font-mono text-sm">
          {confirmed.recoveryCodes.map((code) => (
            <li key={code}>{code}</li>
          ))}
        </ul>
        <Link href="/" className={`${primary} inline-block`}>
          {t("security.continue")}
        </Link>
      </div>
    );
  }

  if (!started.secret) {
    return (
      <form action={start} className="space-y-3">
        <p className="text-sm text-black/70">{t("security.intro")}</p>
        <div>
          <label htmlFor="tf-password" className="block text-sm font-medium">
            {t("security.passwordToStart")}
          </label>
          <input id="tf-password" name="password" type="password" autoComplete="current-password" required className={input} />
        </div>
        {started.error && <ErrorPanel title={t("security.failed")} detail={started.error} />}
        <button type="submit" disabled={starting} className={primary}>
          {t("security.turnOn")}
        </button>
      </form>
    );
  }

  return (
    <form action={confirm} className="space-y-4">
      <ol className="list-decimal space-y-2 pl-5 text-sm text-black/80">
        <li>{t("security.step1")}</li>
        <li>
          {started.qrSvg && (
            <>
              {t("security.scan")}
              <div
                className="my-2 h-48 w-48 rounded-lg bg-white p-2 [&>svg]:h-full [&>svg]:w-full"
                role="img"
                aria-label={t("security.qrLabel")}
                // Generated on our server from the API's otpauth URI.
                dangerouslySetInnerHTML={{ __html: started.qrSvg }}
              />
            </>
          )}
          {t("security.step2")}
          <code className="mt-2 block break-all rounded-lg bg-black/5 px-3 py-2 font-mono text-base tracking-wider">
            {started.secret.match(/.{1,4}/g)?.join(" ")}
          </code>
          <a href={started.uri} className="mt-1 inline-block text-sm underline">
            {t("security.openInApp")}
          </a>
        </li>
        <li>{t("security.step3")}</li>
      </ol>

      <div>
        <label htmlFor="code" className="block text-sm font-medium">
          {t("login.code")}
        </label>
        <input id="code" name="code" inputMode="numeric" autoComplete="one-time-code" required className={input} />
      </div>

      {confirmed.error && <ErrorPanel title={t("security.failed")} detail={confirmed.error} />}

      <button type="submit" disabled={confirming} className={primary}>
        {t("login.verify")}
      </button>
    </form>
  );
}

export function TwoFactorDisable() {
  const t = useT();
  const [state, action, pending] = useActionState(disableTwoFactor, { error: null } as SetupState);

  return (
    <form action={action} className="space-y-3">
      <p className="text-sm text-black/70">{t("security.disableHint")}</p>
      <div>
        <label htmlFor="password" className="block text-sm font-medium">
          {t("src_login_page.password")}
        </label>
        <input id="password" name="password" type="password" autoComplete="current-password" required className={input} />
      </div>
      <div>
        <label htmlFor="disable-code" className="block text-sm font-medium">
          {t("login.code")}
        </label>
        <input id="disable-code" name="code" inputMode="numeric" autoComplete="one-time-code" required className={input} />
      </div>
      {state.error && <ErrorPanel title={t("security.failed")} detail={state.error} />}
      <button
        type="submit"
        disabled={pending}
        className="rounded-xl border border-red-700 px-4 py-3 text-base font-semibold text-red-800 disabled:opacity-60"
      >
        {t("security.turnOff")}
      </button>
    </form>
  );
}

"use client";

import { useActionState, useState } from "react";

import { useT } from "@/components/i18n-provider";
import { ErrorPanel } from "@/components/ui";
import { confirmTwoFactor, disableTwoFactor, startTwoFactor, type TwoFactorState } from "@/lib/two-factor-actions";

const input = "mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-3 text-base";
const primary = "rounded-xl bg-primary px-4 py-3 text-base font-semibold text-on-primary disabled:opacity-60";

/**
 * Two-step sign-in on the account page (tracker G-69): on with the password,
 * a QR code (or key) for the authenticator app and a first code; then the
 * recovery codes, shown here once. Off again with the password and a code.
 */
export function TwoFactorSettings({ enabled }: { enabled: boolean }) {
  // Turned off here: start again from a clean form, so it can be turned
  // straight back on.
  const [off, setOff] = useState(false);

  return <Settings key={off ? "off" : "on"} enabled={enabled && !off} justTurnedOff={off} onTurnedOff={() => setOff(true)} />;
}

function Settings({
  enabled,
  justTurnedOff,
  onTurnedOff,
}: {
  enabled: boolean;
  justTurnedOff: boolean;
  onTurnedOff: () => void;
}) {
  const t = useT();
  const [started, start, starting] = useActionState(startTwoFactor, { error: null } as TwoFactorState);
  const [confirmed, confirm, confirming] = useActionState(confirmTwoFactor, { error: null } as TwoFactorState);
  const [disabled, disable, disabling] = useActionState(async (state: TwoFactorState, form: FormData) => {
    const result = await disableTwoFactor(state, form);
    if (result.off) onTurnedOff();
    return result;
  }, { error: null } as TwoFactorState);
  const [codesSaved, setCodesSaved] = useState(false);

  if (confirmed.recoveryCodes && !codesSaved) {
    return (
      <div className="space-y-3">
        <p className="font-medium text-green-800">{t("account.nowOn")}</p>
        <p className="text-sm text-black/70">{t("account.recoveryHint")}</p>
        <ul className="grid grid-cols-2 gap-2 rounded-xl bg-black/5 p-3 font-mono text-sm" aria-label={t("account.recoveryHint")}>
          {confirmed.recoveryCodes.map((code) => (
            <li key={code}>{code}</li>
          ))}
        </ul>
        <button type="button" className={primary} onClick={() => setCodesSaved(true)}>
          {t("account.done")}
        </button>
      </div>
    );
  }

  if (enabled || confirmed.recoveryCodes) {
    return (
      <form action={disable} className="space-y-3">
        <p className="font-medium text-green-800">{t("account.isOn")}</p>
        <p className="text-sm text-black/70">{t("account.disableHint")}</p>
        <div>
          <label htmlFor="tf-off-password" className="block text-sm font-medium">
            {t("account.passwordLabel")}
          </label>
          <input id="tf-off-password" name="password" type="password" autoComplete="current-password" required className={input} />
        </div>
        <div>
          <label htmlFor="tf-off-code" className="block text-sm font-medium">
            {t("login.code")}
          </label>
          <input id="tf-off-code" name="code" autoComplete="one-time-code" required className={input} />
        </div>
        {disabled.error && <ErrorPanel title={t("account.failed")} detail={disabled.error} />}
        <button
          type="submit"
          disabled={disabling}
          className="rounded-xl border border-red-700 px-4 py-3 text-base font-semibold text-red-700 disabled:opacity-60"
        >
          {t("account.turnOff")}
        </button>
      </form>
    );
  }

  if (!started.secret) {
    return (
      <form action={start} className="space-y-3">
        {justTurnedOff && <p className="font-medium">{t("account.isOff")}</p>}
        <p className="text-sm text-black/70">{t("account.intro")}</p>
        <div>
          <label htmlFor="tf-password" className="block text-sm font-medium">
            {t("account.passwordToStart")}
          </label>
          <input id="tf-password" name="password" type="password" autoComplete="current-password" required className={input} />
        </div>
        {started.error && <ErrorPanel title={t("account.failed")} detail={started.error} />}
        <button type="submit" disabled={starting} className={primary}>
          {t("account.turnOn")}
        </button>
      </form>
    );
  }

  return (
    <form action={confirm} className="space-y-4">
      <ol className="list-decimal space-y-2 pl-5 text-sm text-black/80">
        <li>{t("account.step1")}</li>
        <li>
          {started.qrSvg && (
            <>
              {t("account.scan")}
              <div
                className="my-2 h-48 w-48 rounded-lg bg-white p-2 [&>svg]:h-full [&>svg]:w-full"
                role="img"
                aria-label={t("account.qrLabel")}
                // Generated on our own server from the API's otpauth URI.
                dangerouslySetInnerHTML={{ __html: started.qrSvg }}
              />
            </>
          )}
          {t("account.step2")}
          <code className="mt-2 block break-all rounded-lg bg-black/5 px-3 py-2 font-mono text-base tracking-wider">
            {started.secret.match(/.{1,4}/g)?.join(" ")}
          </code>
          <a href={started.uri} className="mt-1 inline-block text-sm underline">
            {t("account.openInApp")}
          </a>
        </li>
        <li>{t("account.step3")}</li>
      </ol>

      <div>
        <label htmlFor="tf-code" className="block text-sm font-medium">
          {t("login.code")}
        </label>
        <input id="tf-code" name="code" inputMode="numeric" autoComplete="one-time-code" required className={input} />
      </div>

      {confirmed.error && <ErrorPanel title={t("account.failed")} detail={confirmed.error} />}

      <button type="submit" disabled={confirming} className={primary}>
        {t("login.verify")}
      </button>
    </form>
  );
}

"use client";

import { useRouter } from "next/navigation";
import { useEffect, useRef, useState } from "react";

import { addNote, cancelInvite, inviteDriver, messageDrivers, pauseDriver, recordHandIn, releaseDriver, resumeDriver, sendInvite, sendPaper, type ActionResult } from "@/lib/actions";
import { LOCALES, LOCALE_NAMES } from "@/lib/i18n/messages";
import { initials, money, parseAmount } from "@/lib/format";
import type { DriverInvite } from "@/lib/types";
import { useIntentKey } from "@/lib/intent-key";
import { PhoneIcon, UploadIcon } from "./icons";
import { useLocale, useT } from "./i18n";
import { Avatar } from "./kit";
import { Notice, ReasonForm, Sheet } from "./sheet";
import { DateField } from "@/components/date-time-fields";

/**
 * "Add a driver", the approved design's drawer in three steps: details,
 * papers, invite. Nothing is sent until "Send invite"; "Save without
 * sending" keeps the driver on the waiting list. Someone already signed up
 * with that number joins at once, and their papers can be sent here; a new
 * driver adds their papers in the app after signing up.
 */
export function AddDriverButton() {
  const t = useT();
  const router = useRouter();
  const locale = useLocale();
  const [open, setOpen] = useState(false);
  const [step, setStep] = useState<1 | 2 | 3 | 4>(1);
  const [details, setDetails] = useState({ first: "", last: "", phone: "", language: locale as string, vehicle_type: "moto", plate: "" });
  const [result, setResult] = useState<(ActionResult & { joined?: boolean; driverId?: string; sms?: string }) | null>(null);
  const [pending, setPending] = useState(false);
  const intent = useIntentKey();
  const dialog = useRef<HTMLDialogElement>(null);

  useEffect(() => {
    const d = dialog.current;
    if (d === null) return;
    if (open && !d.open) d.showModal();
    if (!open && d.open) d.close();
  }, [open]);

  const close = () => {
    setOpen(false);
    setStep(1);
    setResult(null);
    setDetails({ first: "", last: "", phone: "", language: locale, vehicle_type: "moto", plate: "" });
    router.refresh();
  };
  const name = `${details.first.trim()} ${details.last.trim()}`.trim();
  const submit = async (sendSms: boolean) => {
    setPending(true);
    const answer = await inviteDriver(
      { name, phone: details.phone.trim(), vehicle_type: details.vehicle_type, plate: details.plate.trim(), language: details.language, send_sms: sendSms },
      intent.key(`${details.phone}|${name}|${sendSms}`),
    );
    setPending(false);
    setResult(answer);
    if (answer.ok) {
      intent.done();
      setStep(4);
    }
  };
  const steps = [t("drivers.stepDetails"), t("drivers.stepPapers"), t("drivers.stepInvite")];

  return (
    <>
      <button type="button" className="btn-ink" onClick={() => setOpen(true)}>
        {t("drivers.add")}
      </button>
      <dialog ref={dialog} className="drawer" onClose={close} aria-labelledby="add-driver-title">
        <div className="flex h-full flex-col">
          <div className="px-6 pt-5">
            <div className="flex items-center">
              <h2 id="add-driver-title" className="m-0 flex-1 text-[20px] font-extrabold text-[var(--strong)]">
                {t("drivers.addTitle")}
              </h2>
              <button type="button" className="btn-quiet !h-8 !w-8 !p-0" onClick={close} aria-label={t("common.close")}>
                ✕
              </button>
            </div>
            <ol className="m-0 mt-4 flex list-none gap-2 p-0">
              {steps.map((label, i) => {
                const n = i + 1;
                const current = Math.min(step, 3);
                return (
                  <li key={label} className="flex-1" aria-current={n === current ? "step" : undefined}>
                    <div className="h-1 rounded-full" style={{ background: n < current || step === 4 ? "var(--strong)" : n === current ? "var(--saffron)" : "var(--kit-seg)" }} />
                    <div className="mt-1.5 text-[11px] font-bold" style={{ color: n <= current ? "var(--strong)" : "var(--kit-muted)" }}>
                      {n} {label}
                    </div>
                  </li>
                );
              })}
            </ol>
          </div>

          <div className="flex-1 overflow-y-auto px-6 py-5">
            {step === 1 && (
              <form
                id="add-driver-details"
                className="grid grid-cols-2 gap-3"
                onSubmit={(event) => {
                  event.preventDefault();
                  setStep(2);
                }}
              >
                <label className="field">
                  {t("drivers.firstName")}
                  <input className="input" required minLength={1} maxLength={60} value={details.first} onChange={(e) => setDetails({ ...details, first: e.target.value })} autoComplete="off" />
                </label>
                <label className="field">
                  {t("drivers.lastName")}
                  <input className="input" required minLength={1} maxLength={60} value={details.last} onChange={(e) => setDetails({ ...details, last: e.target.value })} autoComplete="off" />
                </label>
                <label className="field">
                  {t("drivers.phone")}
                  <input type="tel" className="input" required placeholder="+243 81 234 5678" value={details.phone} onChange={(e) => setDetails({ ...details, phone: e.target.value })} autoComplete="off" />
                </label>
                <label className="field">
                  {t("drivers.appLanguage")}
                  <select className="input" value={details.language} onChange={(e) => setDetails({ ...details, language: e.target.value })}>
                    {LOCALES.map((code) => (
                      <option key={code} value={code}>
                        {LOCALE_NAMES[code]}
                      </option>
                    ))}
                  </select>
                </label>
                <fieldset className="field col-span-2 m-0 border-0 p-0">
                  <legend className="mb-1.5">{t("drivers.vehicleType")}</legend>
                  <div className="flex flex-wrap gap-2">
                    {(["moto", "car", "bicycle"] as const).map((type) => (
                      <label key={type} className="chip cursor-pointer">
                        <input type="radio" name="vehicle_type" value={type} checked={details.vehicle_type === type} onChange={() => setDetails({ ...details, vehicle_type: type })} className="sr-only" />
                        {t(`drivers.vehicle.${type}`)}
                      </label>
                    ))}
                  </div>
                </fieldset>
                <label className="field">
                  {t("drivers.plate")}
                  <input className="input" maxLength={20} value={details.plate} onChange={(e) => setDetails({ ...details, plate: e.target.value })} autoComplete="off" />
                </label>
                <label className="field">
                  {t("drivers.cashLimit")}
                  <input className="input" value={t("drivers.cashLimitTastyLife")} readOnly aria-readonly="true" />
                </label>
              </form>
            )}

            {step === 2 && (
              <div className="flex flex-col gap-3">
                <p className="m-0 text-[13px] text-[var(--kit-muted)]">{t("drivers.papersCheckIntro")}</p>
                {(["licence", "id_card", "insurance", "photo"] as const).map((paper) => (
                  <div key={paper} className="flex items-center gap-3 rounded-[14px] border border-[var(--kit-field-line)] px-3.5 py-3">
                    <span className="flex h-8 w-8 items-center justify-center rounded-lg bg-[var(--kit-seg)] text-[var(--kit-muted)]">
                      <UploadIcon />
                    </span>
                    <span className="min-w-0 flex-1">
                      <span className="block text-[13px] font-bold text-[var(--strong)]">{t(`drivers.paper.${paper}`)}</span>
                      <span className="block text-[12px] text-[var(--kit-muted)]">{t(`drivers.paperHint.${paper}`)}</span>
                    </span>
                  </div>
                ))}
                <p className="m-0 rounded-[14px] bg-[var(--pill-amber-bg)] px-3.5 py-3 text-[13px] font-semibold text-[var(--pill-amber)]">{t("drivers.papersAfterJoin")}</p>
              </div>
            )}

            {step === 3 && (
              <div className="flex flex-col gap-4">
                <div className="flex items-center gap-3 rounded-[16px] border border-[var(--kit-field-line)] p-3.5">
                  <Avatar name={name} size={42} />
                  <span className="min-w-0 flex-1">
                    <span className="block text-[15px] font-extrabold text-[var(--strong)]">{name}</span>
                    <span className="block text-[12px] text-[var(--kit-muted)]">
                      {[t(`drivers.vehicle.${details.vehicle_type as "moto" | "car" | "bicycle"}`), details.plate.toUpperCase(), details.phone].filter(Boolean).join(" · ")}
                    </span>
                  </span>
                </div>
                <h3 className="m-0 text-[14px] font-extrabold text-[var(--strong)]">{t("drivers.howJoin")}</h3>
                <ol className="m-0 flex list-none flex-col gap-3 p-0">
                  {[t("drivers.join1", { phone: details.phone }), t("drivers.join2"), t("drivers.join3"), t("drivers.join4")].map((line, i) => (
                    <li key={line} className="flex items-start gap-3 text-[13px]">
                      <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[var(--kit-dark)] text-[12px] font-bold text-white">{i + 1}</span>
                      <span className="pt-0.5">{line}</span>
                    </li>
                  ))}
                </ol>
                <p className="m-0 rounded-[14px] bg-[var(--pill-green-bg)] px-3.5 py-3 text-[13px] font-bold text-[var(--pill-green)]">{t("drivers.nothingSent")}</p>
                <Notice result={result} />
              </div>
            )}

            {step === 4 && result?.ok && (
              <div className="flex flex-col gap-4">
                <Notice result={result} />
                {!result.joined && result.sms === "sent" && <Notice result={{ ok: true, message: t("drivers.smsSent") }} />}
                {!result.joined && result.sms === "not_configured" && <Notice result={{ ok: false, message: t("drivers.smsNotConfigured") }} />}
                {!result.joined && result.sms === "failed" && <Notice result={{ ok: false, message: t("drivers.smsFailed") }} />}
                {result.joined && result.driverId && (
                  <>
                    <p className="m-0 text-[13px] text-[var(--kit-muted)]">{t("drivers.papersIntro")}</p>
                    <SendPaper driverId={result.driverId} open />
                  </>
                )}
              </div>
            )}
          </div>

          <div className="flex items-center gap-2 border-t border-[var(--kit-row)] px-6 py-4">
            {step === 1 && (
              <>
                <button type="button" className="btn-quiet h40" onClick={close}>
                  {t("common.cancel")}
                </button>
                <span className="flex-1" />
                <button type="submit" form="add-driver-details" className="btn-ink">
                  {t("drivers.nextPapers")}
                </button>
              </>
            )}
            {step === 2 && (
              <>
                <button type="button" className="btn-quiet h40" onClick={() => setStep(1)}>
                  {t("drivers.back")}
                </button>
                <span className="flex-1" />
                <button type="button" className="btn-ink" onClick={() => setStep(3)}>
                  {t("drivers.nextInvite")}
                </button>
              </>
            )}
            {step === 3 && (
              <>
                <button type="button" className="btn-quiet h40" onClick={() => setStep(2)} disabled={pending}>
                  {t("drivers.back")}
                </button>
                <span className="flex-1" />
                <button type="button" className="btn-quiet h40" disabled={pending} onClick={() => submit(false)}>
                  {t("drivers.saveWithoutSending")}
                </button>
                <button type="button" className="btn-orange" disabled={pending} onClick={() => submit(true)}>
                  {pending ? t("common.saving") : t("drivers.sendInvite")}
                </button>
              </>
            )}
            {step === 4 && (
              <>
                <span className="flex-1" />
                {result?.joined && result.driverId ? (
                  <button
                    type="button"
                    className="btn-ink"
                    onClick={() => {
                      const id = result.driverId;
                      close();
                      router.push(`/drivers/${id}`);
                    }}
                  >
                    {t("drivers.openPage")}
                  </button>
                ) : (
                  <button type="button" className="btn-ink" onClick={close}>
                    {t("drivers.done")}
                  </button>
                )}
              </>
            )}
          </div>
        </div>
      </dialog>
    </>
  );
}

/** Call, message, send a renewed paper, pause: the buttons beside a driver. */
export function DriverQuickActions({ driverId, name, phone, paused }: { driverId: string; name: string; phone: string | null; paused: boolean }) {
  const t = useT();
  const router = useRouter();
  const intent = useIntentKey();
  const [sheet, setSheet] = useState<"message" | "paper" | "pause" | null>(null);
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <div className="grid grid-cols-2 gap-2">
      {phone ? (
        <a className="btn-quiet h40" href={`tel:${phone}`}>
          {t("live.call")}
        </a>
      ) : (
        <span className="btn-quiet h40 opacity-55" aria-disabled="true">
          {t("live.call")}
        </span>
      )}
      <button type="button" className="btn-quiet h40" onClick={() => setSheet("message")}>
        {t("live.messageOne")}
      </button>
      <button type="button" className="btn-quiet h40 !h-auto min-h-10 whitespace-normal py-2 leading-tight" onClick={() => setSheet("paper")}>
        {t("drivers.uploadRenewed")}
      </button>
      {paused ? (
        <button
          type="button"
          className="btn-quiet h40"
          onClick={async () => {
            const answer = await resumeDriver(driverId);
            setResult(answer.ok ? null : answer);
            router.refresh();
          }}
        >
          {t("drivers.resume")}
        </button>
      ) : (
        <button type="button" className="btn-red-line" onClick={() => setSheet("pause")}>
          {t("drivers.pauseDriver")}
        </button>
      )}
      <div className="col-span-2">
        <Notice result={result} />
      </div>

      <Sheet open={sheet === "message"} title={t("message.titleOne", { name })} intro={t("message.intro")} onClose={() => { setSheet(null); setResult(null); }}>
        <form
          className="flex flex-col gap-4"
          onSubmit={async (event) => {
            event.preventDefault();
            const text = String(new FormData(event.currentTarget).get("text") ?? "").trim();
            setPending(true);
            const answer = await messageDrivers(text, [driverId], intent.key(`${driverId}:${text}`));
            if (answer.ok) intent.done();
            setResult(answer);
            setPending(false);
            if (answer.ok) setSheet(null);
          }}
        >
          <label className="field">
            {t("message.text")}
            <textarea name="text" className="input" required minLength={2} maxLength={300} />
          </label>
          <button type="submit" className="btn-ink" disabled={pending}>
            {pending ? t("common.saving") : t("message.send")}
          </button>
        </form>
      </Sheet>

      <Sheet open={sheet === "paper"} title={t("drivers.uploadRenewed")} intro={t("drivers.papersCheckIntro")} onClose={() => setSheet(null)}>
        <SendPaper driverId={driverId} open />
      </Sheet>

      <Sheet open={sheet === "pause"} title={t("drivers.pauseTitle", { name })} intro={t("drivers.pauseIntro")} onClose={() => setSheet(null)}>
        <ReasonForm
          submitLabel={t("drivers.pauseDriver")}
          onSubmit={async (reason) => {
            const answer = await pauseDriver(driverId, reason);
            if (answer.ok) {
              setSheet(null);
              router.refresh();
            }
            return answer;
          }}
        />
      </Sheet>
    </div>
  );
}

/** Drivers added by name and phone who have not signed up yet. */
export function WaitingDrivers({ invites }: { invites: DriverInvite[] }) {
  const t = useT();
  const [pending, setPending] = useState<string | null>(null);
  const [result, setResult] = useState<ActionResult | null>(null);

  return (
    <section className="panel panel-pad" aria-labelledby="waiting-title">
      <h2 id="waiting-title" className="m-0 text-[15px] font-semibold text-strong">
        {t("drivers.waitingTitle", { count: invites.length })}
      </h2>
      <p className="m-0 mt-1 text-[13px] text-ink-2">{t("drivers.waitingIntro")}</p>
      <ul className="m-0 mt-3 flex list-none flex-col p-0">
        {invites.map((invite) => (
          <li key={invite.id} className="flex flex-wrap items-center gap-3 border-t border-[var(--line-soft)] py-2.5 text-[13px] first:border-t-0">
            <span className="avatar h-8 w-8">{initials(invite.name)}</span>
            <span className="min-w-0 flex-1">
              <span className="block font-medium text-strong">{invite.name}</span>
              <span className="num block text-ink-3">
                {[invite.phone, t(`drivers.vehicle.${invite.vehicle_type}`), invite.plate].filter(Boolean).join(" · ")}
              </span>
            </span>
            {invite.sms_sent_at ? (
              <span className="pill pill-green">{t("drivers.smsSentShort")}</span>
            ) : (
              <button
                type="button"
                className="btn-quiet"
                disabled={pending === invite.id}
                onClick={async () => {
                  setPending(invite.id);
                  setResult(await sendInvite(invite.id));
                  setPending(null);
                }}
              >
                {t("drivers.sendInvite")}
              </button>
            )}
            <button
              type="button"
              className="btn-quiet"
              disabled={pending === invite.id}
              onClick={async () => {
                setPending(invite.id);
                setResult(await cancelInvite(invite.id));
                setPending(null);
              }}
            >
              {t("drivers.remove")}
            </button>
          </li>
        ))}
      </ul>
      <Notice result={result} />
    </section>
  );
}

/** Send one of a driver's papers (licence, ID card, insurance, photo). TastyLife checks it. */
export function SendPaper({ driverId, open = false }: { driverId: string; open?: boolean }) {
  const t = useT();
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <details className="well p-4" open={open}>
      <summary className="cursor-pointer text-[13px] font-semibold text-strong">{t("drivers.sendPaper")}</summary>
      <form
        className="mt-3 flex flex-col gap-3"
        onSubmit={async (event) => {
          event.preventDefault();
          const form = event.currentTarget;
          setPending(true);
          const answer = await sendPaper(driverId, new FormData(form));
          setResult(answer);
          setPending(false);
          if (answer.ok) form.reset();
        }}
      >
        <label className="field">
          {t("drivers.paperType")}
          <select name="type" className="input" defaultValue="licence">
            {(["licence", "id_card", "insurance", "photo"] as const).map((type) => (
              <option key={type} value={type}>
                {t(`drivers.paper.${type}`)}
              </option>
            ))}
          </select>
        </label>
        <label className="field">
          {t("drivers.paperFile")}
          <input name="file" type="file" accept="image/jpeg,image/png,application/pdf" required className="input py-2" />
        </label>
        <label className="field">
          {t("drivers.paperEnds")}
          <DateField name="expires_on"  className="input" />
        </label>
        <Notice result={result} />
        <button type="submit" className="btn btn-primary" disabled={pending}>
          {pending ? t("common.saving") : t("drivers.paperSubmit")}
        </button>
      </form>
    </details>
  );
}

/** Call, pause or resume, and let go: the driver page's buttons. */
export function DriverActions({ driverId, name, phone, paused, canLetGo = true }: { driverId: string; name: string; phone: string | null; paused: boolean; canLetGo?: boolean }) {
  const t = useT();
  const router = useRouter();
  const [sheet, setSheet] = useState<"pause" | "letGo" | null>(null);
  const [result, setResult] = useState<ActionResult | null>(null);

  return (
    <div className="flex flex-col gap-2">
      <div className="grid grid-cols-3 gap-2">
        {phone ? (
          <a className="btn btn-primary px-2" href={`tel:${phone}`}>
            <PhoneIcon /> {t("live.call")}
          </a>
        ) : (
          <span className="btn btn-primary px-2 opacity-55" aria-disabled="true">
            <PhoneIcon /> {t("live.call")}
          </span>
        )}
        {paused ? (
          <button
            type="button"
            className="btn px-2"
            onClick={async () => {
              const answer = await resumeDriver(driverId);
              setResult(answer.ok ? null : answer);
              router.refresh();
            }}
          >
            {t("drivers.resume")}
          </button>
        ) : (
          <button type="button" className="btn px-2" onClick={() => setSheet("pause")}>
            {t("drivers.pause")}
          </button>
        )}
        {canLetGo && (
          <button type="button" className="btn btn-danger px-2" onClick={() => setSheet("letGo")}>
            {t("drivers.letGo")}
          </button>
        )}
      </div>
      <Notice result={result} />

      <Sheet open={sheet === "pause"} title={t("drivers.pauseTitle", { name })} intro={t("drivers.pauseIntro")} onClose={() => setSheet(null)}>
        <ReasonForm
          submitLabel={t("drivers.pause")}
          onSubmit={async (reason) => {
            const answer = await pauseDriver(driverId, reason);
            if (answer.ok) {
              setSheet(null);
              router.refresh();
            }
            return answer;
          }}
        />
      </Sheet>

      <Sheet open={sheet === "letGo"} title={t("drivers.letGoTitle", { name })} intro={t("drivers.letGoIntro")} onClose={() => setSheet(null)}>
        <ReasonForm
          danger
          submitLabel={t("drivers.letGo")}
          onSubmit={async (reason) => {
            const answer = await releaseDriver(driverId, reason);
            if (answer.ok) {
              setSheet(null);
              router.push("/drivers");
            }
            return answer;
          }}
        />
      </Sheet>
    </div>
  );
}

/** "Cash handed in" (approved design): what the driver gave, how, and a receipt number. TastyLife sees it at once. */
export function HandInButton({ driverId, name, held, compact = false }: { driverId: string; name: string; held: { currency: string; held_minor: number }[]; compact?: boolean }) {
  const t = useT();
  const router = useRouter();
  const intent = useIntentKey();
  const [open, setOpen] = useState(false);
  const [currency, setCurrency] = useState(held[0]?.currency ?? "CDF");
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);
  const holds = held.find((h) => h.currency === currency)?.held_minor ?? 0;

  return (
    <>
      <button type="button" className={compact ? "btn-quiet" : "btn-ink self-start"} onClick={() => setOpen(true)}>
        {compact ? t("money.markHandedIn") : t("drivers.recordHandIn")}
      </button>
      <Sheet
        open={open}
        title={t("handIn.title")}
        intro={t("handIn.intro")}
        onClose={() => {
          setOpen(false);
          setResult(null);
        }}
      >
        <div className="mb-4 flex items-center gap-3 rounded-[14px] border border-[var(--kit-field-line)] p-3">
          <Avatar name={name} size={38} />
          <span className="min-w-0 flex-1">
            <span className="block text-[14px] font-extrabold text-[var(--strong)]">{name}</span>
            <span className="num block text-[12px] text-[var(--kit-muted)]">{t("handIn.holds", { amount: money(holds, currency) })}</span>
          </span>
        </div>
        <form
          className="grid grid-cols-2 gap-3"
          onSubmit={async (event) => {
            event.preventDefault();
            const form = new FormData(event.currentTarget);
            const amount = parseAmount(String(form.get("amount") ?? ""));
            if (amount === null) {
              setResult({ ok: false, message: t("drivers.amount", { currency }) });
              return;
            }
            const how = String(form.get("how") ?? "office");
            const reference = String(form.get("reference") ?? "").trim();
            const note = [t(`handIn.how.${how as "office" | "mobile" | "other"}`), reference].filter(Boolean).join(" · ");
            setPending(true);
            const answer = await recordHandIn(driverId, amount, currency, note, intent.key(`${amount}:${currency}`));
            if (answer.ok) {
              intent.done();
              router.refresh();
            }
            setResult(answer);
            setPending(false);
          }}
        >
          {held.length > 1 && (
            <div className="col-span-2 flex gap-2">
              {held.map((h) => (
                <button key={h.currency} type="button" className="chip" aria-current={h.currency === currency ? "true" : undefined} onClick={() => setCurrency(h.currency)}>
                  {h.currency}
                </button>
              ))}
            </div>
          )}
          <label className="field">
            {t("handIn.amount", { currency: currency === "CDF" ? "FC" : currency })}
            <input name="amount" inputMode="decimal" className="input num" required autoComplete="off" defaultValue={holds > 0 ? String(Math.round(holds / 100)) : ""} />
          </label>
          <label className="field">
            {t("handIn.howLabel")}
            <select name="how" className="input" defaultValue="office">
              <option value="office">{t("handIn.how.office")}</option>
              <option value="mobile">{t("handIn.how.mobile")}</option>
              <option value="other">{t("handIn.how.other")}</option>
            </select>
          </label>
          <label className="field col-span-2">
            {t("handIn.reference")}
            <input name="reference" className="input" maxLength={120} autoComplete="off" />
          </label>
          <p className="col-span-2 m-0 text-[12px] text-[var(--kit-muted)]">{t("handIn.lessNote")}</p>
          <div className="col-span-2">
            <Notice result={result} />
          </div>
          <button
            type="button"
            className="btn-quiet h40"
            onClick={() => {
              setOpen(false);
              setResult(null);
            }}
          >
            {t("common.cancel")}
          </button>
          <button type="submit" className="btn-ink" disabled={pending}>
            {pending ? t("common.saving") : t("handIn.record")}
          </button>
        </form>
      </Sheet>
    </>
  );
}

/** The driver page's header: Call, Message, Pause (or Resume), and Let go. */
export function DriverHeaderActions({ driverId, name, phone, paused, canLetGo = true }: { driverId: string; name: string; phone: string | null; paused: boolean; canLetGo?: boolean }) {
  const t = useT();
  const router = useRouter();
  const intent = useIntentKey();
  const [sheet, setSheet] = useState<"message" | "pause" | "letGo" | null>(null);
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <div className="flex flex-wrap items-center gap-2">
      {phone ? (
        <a className="btn-quiet h40" href={`tel:${phone}`}>
          {t("live.call")}
        </a>
      ) : null}
      <button type="button" className="btn-quiet h40" onClick={() => setSheet("message")}>
        {t("live.messageOne")}
      </button>
      {canLetGo && (
        <button type="button" className="btn-quiet h40" onClick={() => setSheet("letGo")}>
          {t("drivers.letGo")}
        </button>
      )}
      {paused ? (
        <button
          type="button"
          className="btn-ink"
          onClick={async () => {
            const answer = await resumeDriver(driverId);
            setResult(answer.ok ? null : answer);
            router.refresh();
          }}
        >
          {t("drivers.resume")}
        </button>
      ) : (
        <button type="button" className="btn-red-line" onClick={() => setSheet("pause")}>
          {t("drivers.pauseDriver")}
        </button>
      )}
      <Notice result={result} />

      <Sheet open={sheet === "message"} title={t("message.titleOne", { name })} intro={t("message.intro")} onClose={() => setSheet(null)}>
        <form
          className="flex flex-col gap-4"
          onSubmit={async (event) => {
            event.preventDefault();
            const text = String(new FormData(event.currentTarget).get("text") ?? "").trim();
            setPending(true);
            const answer = await messageDrivers(text, [driverId], intent.key(`${driverId}:${text}`));
            if (answer.ok) intent.done();
            setResult(answer);
            setPending(false);
            if (answer.ok) setSheet(null);
          }}
        >
          <label className="field">
            {t("message.text")}
            <textarea name="text" className="input" required minLength={2} maxLength={300} />
          </label>
          <button type="submit" className="btn-ink" disabled={pending}>
            {pending ? t("common.saving") : t("message.send")}
          </button>
        </form>
      </Sheet>

      <Sheet open={sheet === "pause"} title={t("drivers.pauseTitle", { name })} intro={t("drivers.pauseIntro")} onClose={() => setSheet(null)}>
        <ReasonForm
          submitLabel={t("drivers.pauseDriver")}
          onSubmit={async (reason) => {
            const answer = await pauseDriver(driverId, reason);
            if (answer.ok) {
              setSheet(null);
              router.refresh();
            }
            return answer;
          }}
        />
      </Sheet>

      <Sheet open={sheet === "letGo"} title={t("drivers.letGoTitle", { name })} intro={t("drivers.letGoIntro")} onClose={() => setSheet(null)}>
        <ReasonForm
          danger
          submitLabel={t("drivers.letGo")}
          onSubmit={async (reason) => {
            const answer = await releaseDriver(driverId, reason);
            if (answer.ok) {
              setSheet(null);
              router.push("/drivers");
            }
            return answer;
          }}
        />
      </Sheet>
    </div>
  );
}

/** The company's own notes about the driver. The driver never sees them. */
export function NotesPanel({ driverId, notes: initial }: { driverId: string; notes: { id: string; body: string; by: string | null; at: string | null }[] }) {
  const t = useT();
  const [notes, setNotes] = useState(initial);
  const [text, setText] = useState("");
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <section className="panel panel-pad flex max-w-[720px] flex-col gap-3">
      <h2 className="panel-title">{t("driver.tabNotes")}</h2>
      <p className="m-0 text-[13px] text-[var(--kit-muted)]">{t("notes.intro")}</p>
      <form
        className="flex flex-col gap-2"
        onSubmit={async (event) => {
          event.preventDefault();
          setPending(true);
          const answer = await addNote(driverId, text.trim());
          setPending(false);
          setResult(answer);
          if (answer.ok && answer.notes) {
            setNotes(answer.notes);
            setText("");
          }
        }}
      >
        <textarea className="input min-h-[80px]" value={text} onChange={(e) => setText(e.target.value)} minLength={2} maxLength={2000} required aria-label={t("notes.write")} placeholder={t("notes.write")} />
        <Notice result={result} />
        <button type="submit" className="btn-ink self-start" disabled={pending || text.trim().length < 2}>
          {pending ? t("common.saving") : t("notes.add")}
        </button>
      </form>
      {notes.length === 0 && <p className="m-0 text-[13px] text-[var(--kit-muted)]">{t("notes.none")}</p>}
      {notes.map((n) => (
        <article key={n.id} className="border-t border-[var(--kit-row)] pt-2.5">
          <p className="m-0 text-[13px] whitespace-pre-wrap">{n.body}</p>
          <p className="m-0 mt-1 text-[11px] text-[var(--kit-muted)]">{[n.by, n.at ? new Date(n.at).toLocaleString() : null].filter(Boolean).join(" · ")}</p>
        </article>
      ))}
    </section>
  );
}

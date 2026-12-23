"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";

import { cancelInvite, inviteDriver, pauseDriver, recordHandIn, releaseDriver, resumeDriver, sendPaper, type ActionResult } from "@/lib/actions";
import { initials, parseAmount } from "@/lib/format";
import type { DriverInvite } from "@/lib/types";
import { useIntentKey } from "@/lib/intent-key";
import { PhoneIcon, PlusIcon } from "./icons";
import { useT } from "./i18n";
import { Notice, ReasonForm, Sheet } from "./sheet";

/**
 * "Add a driver" (portal redesign, Dec 2026): name, phone and vehicle. A
 * driver already signed up joins at once and the company can send their
 * papers; otherwise the company sees how the driver joins with the app.
 */
export function AddDriverButton() {
  const t = useT();
  const router = useRouter();
  const [open, setOpen] = useState(false);
  const [result, setResult] = useState<(ActionResult & { joined?: boolean; driverId?: string }) | null>(null);
  const [pending, setPending] = useState(false);
  const intent = useIntentKey();
  const close = () => {
    setOpen(false);
    setResult(null);
  };
  const step = result?.ok ? 2 : 1;

  return (
    <>
      <button type="button" className="btn btn-primary" onClick={() => setOpen(true)}>
        <PlusIcon /> {t("drivers.add")}
      </button>
      <Sheet open={open} title={t("drivers.addTitle")} intro={step === 1 ? t("drivers.addIntro") : undefined} onClose={close}>
        <ol className="m-0 mb-5 flex list-none gap-2 p-0" aria-label={t("drivers.addTitle")}>
          {[t("drivers.stepDetails"), result?.joined ? t("drivers.stepPapers") : t("drivers.stepJoin")].map((label, i) => (
            <li key={label} className="flex-1" aria-current={i + 1 === step ? "step" : undefined}>
              <div className="h-1.5 rounded-full" style={{ background: i + 1 < step ? "var(--strong)" : i + 1 === step ? "var(--saffron)" : "var(--track)" }} />
              <div className="mt-1.5 text-[12px] font-semibold" style={{ color: i + 1 <= step ? "var(--strong)" : "var(--ink-3)" }}>
                {i + 1} {label}
              </div>
            </li>
          ))}
        </ol>

        {step === 1 && (
          <form
            className="flex flex-col gap-4"
            onSubmit={async (event) => {
              event.preventDefault();
              const form = new FormData(event.currentTarget);
              const details = {
                name: String(form.get("name") ?? "").trim(),
                phone: String(form.get("phone") ?? "").trim(),
                vehicle_type: String(form.get("vehicle_type") ?? "moto"),
                plate: String(form.get("plate") ?? "").trim(),
              };
              setPending(true);
              const answer = await inviteDriver(details, intent.key(`${details.phone}|${details.name}`));
              if (answer.ok) intent.done();
              setResult(answer);
              setPending(false);
            }}
          >
            <label className="field">
              {t("drivers.name")}
              <input name="name" className="input" required minLength={2} maxLength={120} autoComplete="off" />
            </label>
            <label className="field">
              {t("drivers.phone")}
              <input name="phone" type="tel" className="input" required placeholder="+243 81 234 5678" autoComplete="off" />
            </label>
            <fieldset className="field m-0 border-0 p-0">
              <legend className="mb-1.5">{t("drivers.vehicleType")}</legend>
              <div className="flex flex-wrap gap-2">
                {(["moto", "car", "bicycle"] as const).map((type, i) => (
                  <label key={type} className="chip cursor-pointer has-[:checked]:border-[var(--strong)] has-[:checked]:font-semibold">
                    <input type="radio" name="vehicle_type" value={type} defaultChecked={i === 0} className="sr-only" />
                    {t(`drivers.vehicle.${type}`)}
                  </label>
                ))}
              </div>
            </fieldset>
            <label className="field">
              {t("drivers.plate")}
              <input name="plate" className="input" maxLength={20} autoComplete="off" />
            </label>
            <Notice result={result} />
            <button type="submit" className="btn btn-primary" disabled={pending}>
              {pending ? t("common.saving") : t("drivers.addSubmit")}
            </button>
          </form>
        )}

        {step === 2 && result?.joined && result.driverId && (
          <div className="flex flex-col gap-4">
            <Notice result={result} />
            <p className="m-0 text-[13px] text-ink-2">{t("drivers.papersIntro")}</p>
            <SendPaper driverId={result.driverId} open />
            <button
              type="button"
              className="btn btn-primary"
              onClick={() => {
                const id = result.driverId;
                close();
                router.push(`/drivers/${id}`);
              }}
            >
              {t("drivers.openPage")}
            </button>
          </div>
        )}

        {step === 2 && !result?.joined && (
          <div className="flex flex-col gap-4">
            <Notice result={result} />
            <h3 className="m-0 text-[14px] font-semibold text-strong">{t("drivers.howJoin")}</h3>
            <ol className="m-0 flex list-none flex-col gap-3 p-0">
              {([t("drivers.howJoin1"), t("drivers.howJoin2"), t("drivers.howJoin3")] as const).map((line, i) => (
                <li key={line} className="flex items-start gap-3 text-[13px]">
                  <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-[var(--strong)] text-[12px] font-bold text-[var(--panel-solid)]">{i + 1}</span>
                  <span className="pt-0.5">{line}</span>
                </li>
              ))}
            </ol>
            <button type="button" className="btn btn-primary" onClick={close}>
              {t("drivers.done")}
            </button>
          </div>
        )}
      </Sheet>
    </>
  );
}

/** Drivers added by name and phone who have not signed up yet. */
export function WaitingDrivers({ invites }: { invites: DriverInvite[] }) {
  const t = useT();
  const [pending, setPending] = useState<string | null>(null);
  const [result, setResult] = useState<ActionResult | null>(null);

  return (
    <section className="card p-5" aria-labelledby="waiting-title">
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
            <button
              type="button"
              className="btn btn-danger"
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
          <input name="expires_on" type="date" className="input" />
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
export function DriverActions({ driverId, name, phone, paused }: { driverId: string; name: string; phone: string | null; paused: boolean }) {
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
        <button type="button" className="btn btn-danger px-2" onClick={() => setSheet("letGo")}>
          {t("drivers.letGo")}
        </button>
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

/** "Record hand-in": cash a driver gave the fleet. */
export function HandInButton({ driverId, name, held }: { driverId: string; name: string; held: { currency: string; held_minor: number }[] }) {
  const t = useT();
  const router = useRouter();
  const intent = useIntentKey();
  const [open, setOpen] = useState(false);
  const [currency, setCurrency] = useState(held[0]?.currency ?? "CDF");
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <>
      <button type="button" className="btn btn-sm self-start" onClick={() => setOpen(true)}>
        {t("drivers.recordHandIn")}
      </button>
      <Sheet
        open={open}
        title={t("drivers.handInTitle", { name })}
        intro={t("drivers.handInIntro")}
        onClose={() => {
          setOpen(false);
          setResult(null);
        }}
      >
        <form
          className="flex flex-col gap-4"
          onSubmit={async (event) => {
            event.preventDefault();
            const form = new FormData(event.currentTarget);
            const amount = parseAmount(String(form.get("amount") ?? ""));
            if (amount === null) {
              setResult({ ok: false, message: t("drivers.amount", { currency }) });
              return;
            }
            setPending(true);
            const answer = await recordHandIn(driverId, amount, currency, String(form.get("note") ?? "").trim(), intent.key(`${amount}:${currency}`));
            if (answer.ok) {
              intent.done();
              router.refresh();
            }
            setResult(answer);
            setPending(false);
          }}
        >
          {held.length > 1 && (
            <div className="flex gap-2">
              {held.map((h) => (
                <button
                  key={h.currency}
                  type="button"
                  className="chip"
                  aria-current={h.currency === currency ? "true" : undefined}
                  onClick={() => setCurrency(h.currency)}
                >
                  {h.currency}
                </button>
              ))}
            </div>
          )}
          <label className="field">
            {t("drivers.amount", { currency: currency === "CDF" ? "FC" : currency })}
            <input name="amount" inputMode="decimal" className="input num" required autoComplete="off" />
          </label>
          <label className="field">
            {t("common.reason")}
            <input name="note" className="input" maxLength={255} />
          </label>
          <Notice result={result} />
          <button type="submit" className="btn btn-primary" disabled={pending}>
            {pending ? t("common.saving") : t("drivers.recordHandIn")}
          </button>
        </form>
      </Sheet>
    </>
  );
}

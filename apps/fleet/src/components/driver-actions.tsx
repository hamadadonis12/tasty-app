"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";

import { addDriver, pauseDriver, recordHandIn, releaseDriver, resumeDriver, type ActionResult } from "@/lib/actions";
import { parseAmount } from "@/lib/format";
import { useIntentKey } from "@/lib/intent-key";
import { PhoneIcon, PlusIcon } from "./icons";
import { useT } from "./i18n";
import { Notice, ReasonForm, Sheet } from "./sheet";

/** "Add a new driver": a sign-up from the driver app, found by phone number. */
export function AddDriverButton() {
  const t = useT();
  const [open, setOpen] = useState(false);
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);
  const intent = useIntentKey();

  return (
    <>
      <button type="button" className="btn btn-primary" onClick={() => setOpen(true)}>
        <PlusIcon /> {t("drivers.add")}
      </button>
      <Sheet
        open={open}
        title={t("drivers.addTitle")}
        intro={t("drivers.addIntro")}
        onClose={() => {
          setOpen(false);
          setResult(null);
        }}
      >
        <form
          className="flex flex-col gap-4"
          onSubmit={async (event) => {
            event.preventDefault();
            const phone = String(new FormData(event.currentTarget).get("phone") ?? "").trim();
            setPending(true);
            const answer = await addDriver(phone, intent.key(phone));
            if (answer.ok) intent.done();
            setResult(answer);
            setPending(false);
          }}
        >
          <label className="field">
            {t("drivers.phone")}
            <input name="phone" type="tel" className="input" required placeholder="+243 81 234 5678" autoComplete="off" />
          </label>
          <Notice result={result} />
          <button type="submit" className="btn btn-primary" disabled={pending}>
            {pending ? t("common.saving") : t("drivers.addSubmit")}
          </button>
        </form>
      </Sheet>
    </>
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

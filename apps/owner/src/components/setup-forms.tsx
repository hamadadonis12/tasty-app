"use client";

import { useState, useTransition } from "react";

import { addBranch, saveProfile, submitSetup } from "@/lib/actions";
import { useIntentKey } from "@/lib/intent-key";
import { ErrorPanel, FieldError } from "@/components/ui";
import { BranchMapPicker } from "@/components/branch-map-picker";
import { DEFAULT_CENTRE, positionProblem } from "@/lib/map-tiles";
import { prepProblem } from "@/lib/price-input";
import type { Setup } from "@/lib/types";
import { useT } from "@/components/i18n-provider";
import type { MessageKey } from "@/lib/i18n/translate";

const input = "mt-1 min-h-11 w-full rounded-xl border border-black/15 bg-white px-3 text-sm";
const primary = "min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-60";

/**
 * Getting a new restaurant ready to take orders (audit G-120).
 *
 * The checklist comes from the API, which also refuses to switch a restaurant
 * on before it is complete; this page only helps the owner work through it.
 * Hours and the menu have their own pages, linked from their steps.
 */
const POSITION_KEYS = {
  missing: "setup.positionMissing",
  notNumber: "setup.positionNotNumber",
  latRange: "setup.latRange",
  lngRange: "setup.lngRange",
} as const;

export function SetupForms({
  setup,
  map = { tileUrl: "https://tile.openstreetmap.org/{z}/{x}/{y}.png", attribution: "&copy; OpenStreetMap contributors" },
}: {
  setup: Setup;
  map?: { tileUrl: string; attribution: string };
}) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [description, setDescription] = useState(setup.description ?? "");
  const [cuisine, setCuisine] = useState(setup.cuisine ?? "");
  // Started with what the application said (staging report, finding 9).
  const fromApplication = setup.from_application ?? null;
  const [branch, setBranch] = useState({
    name: fromApplication?.name ?? "",
    address: fromApplication?.address ?? "",
    city: fromApplication?.city || "Kinshasa",
    lat: "",
    lng: "",
    phone: "",
    prep: "20",
  });
  const adding = useIntentKey();
  // Problems are said once Add branch has been pressed (staging report,
  // S13): an impossible position used to grey the button out in silence.
  const [triedBranch, setTriedBranch] = useState(false);

  function run(action: () => Promise<{ ok: boolean; message: string | null }>, success: string) {
    setError(null);
    setMessage(null);
    startTransition(async () => {
      const result = await action();
      if (result.ok) setMessage(success);
      else setError(result.message);
    });
  }

  const lat = Number(branch.lat.replace(",", "."));
  const lng = Number(branch.lng.replace(",", "."));
  const position = positionProblem(branch.lat, branch.lng);
  const branchProblems: Partial<Record<keyof typeof branch, string>> = {
    ...(branch.name.trim() === "" ? { name: t("setup.required") } : {}),
    ...(branch.address.trim() === "" ? { address: t("setup.required") } : {}),
    ...(branch.city.trim() === "" ? { city: t("setup.required") } : {}),
    ...(position === "latRange" ? { lat: t(POSITION_KEYS.latRange) } : {}),
    ...(position === "lngRange" ? { lng: t(POSITION_KEYS.lngRange) } : {}),
    ...(prepProblem(branch.prep, { required: true }) ? { prep: t("field.prepRange") } : {}),
  };
  const positionMessage = position === "missing" || position === "notNumber" ? t(POSITION_KEYS[position]) : null;
  const branchValid = Object.keys(branchProblems).length === 0 && position === null;
  const shown = triedBranch ? branchProblems : {};

  return (
    <div className="space-y-6">
      <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_16rem]">
        <ol className="divide-y divide-line overflow-hidden rounded-[1.125rem] border border-line" aria-label={t("setup.checklist")}>
          {setup.steps.map((step, index) => (
            <li key={step.key} className="flex items-center gap-3 px-4 py-3 text-sm">
              {step.done ? (
                <span aria-hidden="true" className="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-success text-surface">
                  <svg viewBox="0 0 16 16" className="h-3.5 w-3.5" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round"><path d="m3.5 8.5 3 3 6-7" /></svg>
                </span>
              ) : (
                <span aria-hidden="true" className="tl-num inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full border border-line-strong text-xs font-semibold text-ink-muted">
                  {index + 1}
                </span>
              )}
              <span className={`min-w-0 flex-1 ${step.done ? "text-ink-muted line-through decoration-line-strong" : "font-semibold text-ink"}`}>
                {t(`setup.step.${step.key}` as MessageKey)}
                {typeof step.count === "number" && <span className="font-normal text-ink-subtle no-underline"> · {t("setup.dishCount", { count: step.count })}</span>}
              </span>
              <span className="sr-only">{step.done ? t("setup.done") : t("setup.todo")}</span>
            </li>
          ))}
        </ol>
        <div className="rounded-[1.125rem] border border-line bg-muted p-4">
          <p className="text-sm text-ink-muted">{t("setup.progress")}</p>
          <p className="tl-display tl-num mt-1 text-[2rem] font-semibold leading-none text-ink">
            {t("setup.progressCount", { done: setup.steps.filter((s) => s.done).length, total: setup.steps.length })}
          </p>
          <div aria-hidden="true" className="mt-3 h-2 rounded-full bg-line">
            <div className="h-2 rounded-full bg-brand" style={{ width: `${setup.steps.length ? (setup.steps.filter((s) => s.done).length / setup.steps.length) * 100 : 0}%` }} />
          </div>
        </div>
      </div>

      <section className="space-y-3">
        <h2 className="font-semibold">{t("setup.profile")}</h2>
        <label className="block text-sm">
          <span className="font-medium">{t("setup.description")}</span>
          <textarea
            value={description}
            maxLength={1000}
            onChange={(event) => setDescription(event.target.value)}
            className={`${input} min-h-24 py-2`}
          />
        </label>
        <label className="block text-sm">
          <span className="font-medium">{t("setup.cuisine")}</span>
          <input value={cuisine} maxLength={120} onChange={(event) => setCuisine(event.target.value)} className={input} />
        </label>
        <button
          type="button"
          disabled={pending}
          onClick={() => run(() => saveProfile(setup.id, description, cuisine), t("common.saved"))}
          className={primary}
        >
          {t("common.save")}
        </button>
      </section>

      <section className="space-y-3">
        <h2 className="font-semibold">{t("setup.addBranch")}</h2>
        <p className="text-sm text-black/65">{t("setup.branchHelp")}</p>
        {fromApplication && (
          <p className="text-sm text-black/65">{t("setup.fromApplication", { count: fromApplication.branch_count })}</p>
        )}
        <BranchMapPicker
          tileUrl={map.tileUrl}
          attribution={map.attribution}
          centre={position === null ? { lat, lng } : DEFAULT_CENTRE}
          value={position === null ? { lat, lng } : null}
          onPick={(point) => setBranch((current) => ({ ...current, lat: String(point.lat), lng: String(point.lng) }))}
        />
        {triedBranch && positionMessage && <FieldError id="branch-position-error" message={positionMessage} />}
        <div className="grid gap-3 sm:grid-cols-2">
          {(
            [
              ["name", "setup.branchName"],
              ["address", "setup.branchAddress"],
              ["city", "setup.branchCity"],
              ["phone", "setup.branchPhone"],
              ["lat", "setup.branchLat"],
              ["lng", "setup.branchLng"],
              ["prep", "setup.branchPrep"],
            ] as const
          ).map(([field, label]) => (
            <label key={field} className="block text-sm">
              <span className="font-medium">{t(label)}</span>
              <input
                value={branch[field]}
                inputMode={field === "lat" || field === "lng" || field === "prep" ? "decimal" : undefined}
                aria-invalid={shown[field] ? true : undefined}
                aria-describedby={shown[field] ? `branch-${field}-error` : undefined}
                onChange={(event) => setBranch({ ...branch, [field]: event.target.value })}
                className={input}
              />
              <FieldError id={`branch-${field}-error`} message={shown[field]} />
            </label>
          ))}
        </div>
        <button
          type="button"
          disabled={pending}
          onClick={() => {
            setTriedBranch(true);
            if (!branchValid) return;
            run(async () => {
              const result = await addBranch(
                setup.id,
                {
                  name: branch.name.trim(),
                  address: branch.address.trim(),
                  city: branch.city.trim(),
                  lat,
                  lng,
                  ...(branch.phone.trim() ? { contact_phone: branch.phone.trim() } : {}),
                  preparation_minutes: Number(branch.prep),
                },
                adding.key(JSON.stringify(branch)),
              );
              if (result.ok) {
                adding.done();
                setTriedBranch(false);
                setBranch({ name: "", address: "", city: branch.city, lat: "", lng: "", phone: "", prep: "20" });
              }
              return result;
            }, t("setup.branchAdded"));
          }}
          className={primary}
        >
          {t("setup.addBranchButton")}
        </button>
      </section>

      <section className="space-y-3">
        <h2 className="font-semibold">{t("setup.goLive")}</h2>
        {setup.submitted_at ? (
          <p className="text-sm">{t("setup.submitted")}</p>
        ) : (
          <>
            <p className="text-sm text-black/65">{setup.ready ? t("setup.readyHelp") : t("setup.notReadyHelp")}</p>
            <button
              type="button"
              disabled={pending || !setup.ready || setup.status !== "pending"}
              onClick={() => run(() => submitSetup(setup.id), t("setup.submitted"))}
              className={primary}
            >
              {t("setup.submit")}
            </button>
          </>
        )}
      </section>

      {message && <p className="text-sm text-black/65">{message}</p>}
      {error && <ErrorPanel title={t("setup.failed")} detail={error} />}
    </div>
  );
}

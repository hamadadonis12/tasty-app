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

const input = "mt-1 min-h-11 w-full rounded-xl border border-line-strong bg-surface px-3 text-sm";

/** Where each step is done. */
const STEP_LINKS: Record<string, string> = { profile: "#profile", branch: "#add-branch", hours: "/hours", menu: "/menu", compliance: "/compliance" };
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

  const doneCount = setup.steps.filter((st) => st.done).length;
  const [profileOpen, setProfileOpen] = useState(() => !setup.steps.find((st) => st.key === "profile")?.done);
  const [branchOpen, setBranchOpen] = useState(() => !setup.steps.find((st) => st.key === "branch")?.done);
  const next = setup.steps.find((st) => !st.done) ?? null;

  return (
    <div className="space-y-4">
      {/* Where the restaurant stands, and the one thing to do next (agreed design). */}
      <section aria-labelledby={`setup-${setup.id}`} className="flex flex-wrap items-center gap-5 rounded-panel bg-[#2B2826] p-5 text-snow shadow-[0_18px_40px_rgba(20,16,12,.18)]">
        <span className="relative inline-flex h-16 w-16 shrink-0 items-center justify-center" aria-hidden="true">
          <svg viewBox="0 0 36 36" className="absolute inset-0 h-16 w-16 -rotate-90">
            <circle cx="18" cy="18" r="15.5" fill="none" stroke="rgba(255,255,255,.14)" strokeWidth="4" />
            <circle
              cx="18"
              cy="18"
              r="15.5"
              fill="none"
              stroke="#FF9930"
              strokeWidth="4"
              strokeLinecap="round"
              strokeDasharray={`${(doneCount / Math.max(1, setup.steps.length)) * 97.4} 97.4`}
            />
          </svg>
          <span className="tl-num text-base font-extrabold">
            {doneCount}/{setup.steps.length}
          </span>
        </span>
        <div className="min-w-0 flex-1">
          <h2 id={`setup-${setup.id}`} className="text-lg font-extrabold">
            {setup.status === "active"
              ? t("setup.bannerLive")
              : setup.submitted_at
                ? t("setup.bannerSubmitted")
                : next
                  ? t("setup.bannerNext", { count: setup.steps.length - doneCount, step: t(`setup.stepShort.${next.key}` as MessageKey) })
                  : t("setup.bannerReady")}
          </h2>
          <p className="text-sm text-snow/70">
            {setup.status === "active" ? t("setup.bannerLiveBody") : setup.submitted_at ? t("setup.submitted") : t("setup.bannerBody")}
          </p>
        </div>
        {setup.status === "pending" && !setup.submitted_at && (
          <button
            type="button"
            disabled={pending || !setup.ready}
            title={setup.ready ? undefined : t("setup.notReadyHelp")}
            onClick={() => run(() => submitSetup(setup.id), t("setup.submitted"))}
            className="min-h-11 rounded-control bg-brand px-4 text-sm font-bold text-[#141414] disabled:bg-snow/15 disabled:text-snow/60"
          >
            {t("setup.submit")}
          </button>
        )}
      </section>

      <ol className="divide-y divide-line rounded-panel border bg-surface px-5" aria-label={t("setup.checklist")}>
        {setup.steps.map((step, index) => {
          const isNext = next?.key === step.key;
          return (
            <li key={step.key} className="flex items-center gap-3 py-3.5">
              {step.done ? (
                <span aria-hidden="true" className="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-success text-snow">
                  <svg viewBox="0 0 16 16" className="h-3.5 w-3.5" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round"><path d="m3.5 8.5 3 3 6-7" /></svg>
                </span>
              ) : (
                <span
                  aria-hidden="true"
                  className={`tl-num inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full border-2 text-xs font-extrabold ${isNext ? "border-brand text-brand-text" : "border-line-strong text-ink-muted"}`}
                >
                  {index + 1}
                </span>
              )}
              <span className="min-w-0 flex-1">
                <span className="block font-extrabold text-ink">{t(`setup.stepShort.${step.key}` as MessageKey)}</span>
                <span className={`block text-xs ${step.done ? "text-ink-muted" : isNext ? "text-warning" : "text-ink-muted"}`}>
                  {typeof step.count === "number" ? t("setup.dishCount", { count: step.count }) : t(`setup.step.${step.key}` as MessageKey)}
                </span>
              </span>
              <span className="sr-only">{step.done ? t("setup.done") : t("setup.todo")}</span>
              {!step.done && (
                <a
                  href={STEP_LINKS[step.key] ?? "#"}
                  onClick={() => {
                    // The two forms on this page open when their step is chosen.
                    if (step.key === "profile") setProfileOpen(true);
                    if (step.key === "branch") setBranchOpen(true);
                  }}
                  className={`inline-flex min-h-10 shrink-0 items-center rounded-control px-4 text-sm font-bold ${isNext ? "bg-brand text-[#141414]" : "border border-line-strong bg-surface text-ink hover:bg-muted"}`}
                >
                  {t("setup.doIt")}
                </a>
              )}
            </li>
          );
        })}
      </ol>

      <div id="profile" className="scroll-mt-28 rounded-panel border bg-surface px-5">
        <button
          type="button"
          aria-expanded={profileOpen}
          onClick={() => setProfileOpen((v) => !v)}
          className="flex min-h-14 w-full items-center justify-between text-left text-[0.9375rem] font-extrabold text-ink"
        >
          {t("setup.profile")}
          <span aria-hidden="true" className={`text-ink-subtle transition-transform ${profileOpen ? "rotate-90" : ""}`}>›</span>
        </button>
      {profileOpen && (
      <section className="space-y-3 pb-5">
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
      )}
      </div>

      <div id="add-branch" className="scroll-mt-28 rounded-panel border bg-surface px-5">
        <button
          type="button"
          aria-expanded={branchOpen}
          onClick={() => setBranchOpen((v) => !v)}
          className="flex min-h-14 w-full items-center justify-between text-left text-[0.9375rem] font-extrabold text-ink"
        >
          {t("setup.addBranch")}
          <span aria-hidden="true" className={`text-ink-subtle transition-transform ${branchOpen ? "rotate-90" : ""}`}>›</span>
        </button>
      {branchOpen && (
      <section className="space-y-3 pb-5">
        <p className="text-sm text-ink-muted">{t("setup.branchHelp")}</p>
        {fromApplication && (
          <p className="text-sm text-ink-muted">{t("setup.fromApplication", { count: fromApplication.branch_count })}</p>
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
      )}
      </div>

      {message && <p className="text-sm text-ink-muted">{message}</p>}
      {error && <ErrorPanel title={t("setup.failed")} detail={error} />}
    </div>
  );
}

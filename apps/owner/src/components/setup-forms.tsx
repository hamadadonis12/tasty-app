"use client";

import { useState, useTransition } from "react";

import { addBranch, saveProfile, submitSetup } from "@/lib/actions";
import { useIntentKey } from "@/lib/intent-key";
import { ErrorPanel, Pill } from "@/components/ui";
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
export function SetupForms({ setup }: { setup: Setup }) {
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

  function run(action: () => Promise<{ ok: boolean; message: string | null }>, success: string) {
    setError(null);
    setMessage(null);
    startTransition(async () => {
      const result = await action();
      if (result.ok) setMessage(success);
      else setError(result.message);
    });
  }

  const lat = Number(branch.lat);
  const lng = Number(branch.lng);
  const branchValid =
    branch.name.trim() !== "" &&
    branch.address.trim() !== "" &&
    branch.city.trim() !== "" &&
    branch.lat.trim() !== "" &&
    branch.lng.trim() !== "" &&
    Number.isFinite(lat) &&
    Number.isFinite(lng) &&
    Math.abs(lat) <= 90 &&
    Math.abs(lng) <= 180;

  return (
    <div className="space-y-6">
      <ol className="space-y-2" aria-label={t("setup.checklist")}>
        {setup.steps.map((step) => (
          <li key={step.key} className="flex items-center gap-2 text-sm">
            <Pill tone={step.done ? "good" : "warn"}>{step.done ? t("setup.done") : t("setup.todo")}</Pill>
            <span>{t(`setup.step.${step.key}` as MessageKey)}</span>
          </li>
        ))}
      </ol>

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
                onChange={(event) => setBranch({ ...branch, [field]: event.target.value })}
                className={input}
              />
            </label>
          ))}
        </div>
        <button
          type="button"
          disabled={pending || !branchValid}
          onClick={() =>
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
                  preparation_minutes: Math.max(5, Math.min(180, Number(branch.prep) || 20)),
                },
                adding.key(JSON.stringify(branch)),
              );
              if (result.ok) {
                adding.done();
                setBranch({ name: "", address: "", city: branch.city, lat: "", lng: "", phone: "", prep: "20" });
              }
              return result;
            }, t("setup.branchAdded"))
          }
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

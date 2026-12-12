"use client";

import { useState, useTransition } from "react";
import { useRouter } from "next/navigation";

import { useLocale, useT } from "@/components/i18n-provider";
import { shortDateTime } from "@/lib/format";
import { activateZoneVersion, deactivateZone, renameZone, setZoneBranches } from "@/lib/zones-actions";
import type { ZoneDetail } from "@/lib/zones-types";

/**
 * Beside the map on a zone's page (enterprise gaps A4): the version history
 * with "Put in use", switching the zone off, renaming it, and choosing
 * which branches deliver within it.
 */
const button = "rounded-lg border border-black/20 px-3 py-1.5 text-xs font-semibold disabled:opacity-50";

function Status({ result }: { result: { ok: boolean; text: string } | null }) {
  if (!result) return null;
  return (
    <p role="status" className={result.ok ? "mt-2 text-xs text-emerald-800" : "mt-2 text-xs text-red-800"}>
      {result.text}
    </p>
  );
}

export function ZoneHistory({ zone }: { zone: ZoneDetail }) {
  const t = useT();
  const locale = useLocale();
  const router = useRouter();
  const [pending, start] = useTransition();
  const [result, setResult] = useState<{ ok: boolean; text: string } | null>(null);
  const [reason, setReason] = useState("");

  const activate = (versionId: string, version: number) => {
    const question = zone.active ? t("zones.confirmSwitch", { version }) : t("zones.confirmActivate", { version });
    if (!window.confirm(question)) return;
    start(async () => {
      const r = await activateZoneVersion({ zoneId: zone.id, versionId, reason });
      setResult({ ok: r.ok, text: r.message });
      if (r.ok) {
        setReason("");
        router.refresh();
      }
    });
  };

  const switchOff = () => {
    const inZone = zone.branches.filter((b) => b.in_this_zone).length;
    if (!window.confirm(t("zones.confirmDeactivate", { count: inZone }))) return;
    start(async () => {
      const r = await deactivateZone({ zoneId: zone.id, reason });
      setResult({ ok: r.ok, text: r.message });
      if (r.ok) router.refresh();
    });
  };

  return (
    <div className="space-y-3 text-sm">
      <label className="block">
        <span className="block text-xs text-black/65">{t("zones.reason")}</span>
        <input value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} className="w-full rounded-lg border border-black/20 px-2 py-1" />
      </label>
      <ol className="space-y-2">
        {zone.history.map((v) => (
          <li key={v.id} className="rounded-xl border border-black/10 p-2">
            <div className="flex items-center justify-between gap-2">
              <span className="font-medium">
                {t("zones.versionLabel", { version: v.version })}{" "}
                <span className={v.status === "active" ? "text-emerald-800" : "text-black/60"}>{t(`zones.status.${v.status}`)}</span>
              </span>
              {v.status !== "active" && (
                <button type="button" className={button} disabled={pending} onClick={() => activate(v.id, v.version)}>
                  {t("zones.putInUse")}
                </button>
              )}
            </div>
            <p className="text-xs text-black/65">
              {t("zones.versionMeta", {
                cells: v.cell_count,
                who: v.saved_by ?? "—",
                when: v.saved_at ? shortDateTime(v.saved_at, locale) : "—",
              })}
              {v.activated_at && ` ${t("zones.activatedMeta", { who: v.activated_by ?? "—", when: shortDateTime(v.activated_at, locale) })}`}
            </p>
            {v.note && <p className="text-xs">{v.note}</p>}
          </li>
        ))}
      </ol>
      {zone.active && (
        <button type="button" className={`${button} border-red-300 text-red-800`} disabled={pending} onClick={switchOff}>
          {t("zones.deactivate")}
        </button>
      )}
      <Status result={result} />
    </div>
  );
}

export function ZoneRename({ zone }: { zone: ZoneDetail }) {
  const t = useT();
  const router = useRouter();
  const [name, setName] = useState(zone.name);
  const [pending, start] = useTransition();
  const [result, setResult] = useState<{ ok: boolean; text: string } | null>(null);

  return (
    <form
      className="flex items-end gap-2 text-sm"
      onSubmit={(e) => {
        e.preventDefault();
        start(async () => {
          const r = await renameZone({ zoneId: zone.id, name });
          setResult({ ok: r.ok, text: r.message });
          if (r.ok) router.refresh();
        });
      }}
    >
      <label>
        <span className="block text-xs text-black/65">{t("zones.name")}</span>
        <input value={name} onChange={(e) => setName(e.target.value)} maxLength={120} className="rounded-lg border border-black/20 px-2 py-1" />
      </label>
      <button type="submit" className={button} disabled={pending || name.trim() === zone.name}>
        {t("common.save")}
      </button>
      <Status result={result} />
    </form>
  );
}

export function ZoneBranches({ zone }: { zone: ZoneDetail }) {
  const t = useT();
  const router = useRouter();
  const [chosen, setChosen] = useState<Set<string>>(() => new Set(zone.branches.filter((b) => b.in_this_zone).map((b) => b.id)));
  const [filter, setFilter] = useState("");
  const [pending, start] = useTransition();
  const [result, setResult] = useState<{ ok: boolean; text: string } | null>(null);

  const shown = zone.branches.filter((b) => `${b.restaurant ?? ""} ${b.name}`.toLowerCase().includes(filter.trim().toLowerCase()));

  return (
    <div className="space-y-2 text-sm">
      {!zone.active && <p className="rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-900">{t("zones.offWarning")}</p>}
      <input
        value={filter}
        onChange={(e) => setFilter(e.target.value)}
        placeholder={t("zones.findBranch")}
        aria-label={t("zones.findBranch")}
        className="w-full rounded-lg border border-black/20 px-2 py-1"
      />
      <ul className="max-h-72 space-y-1 overflow-y-auto">
        {shown.map((b) => (
          <li key={b.id}>
            <label className="flex items-start gap-2">
              <input
                type="checkbox"
                checked={chosen.has(b.id)}
                onChange={(e) =>
                  setChosen((current) => {
                    const next = new Set(current);
                    if (e.target.checked) next.add(b.id);
                    else next.delete(b.id);
                    return next;
                  })
                }
              />
              <span>
                {b.restaurant ? `${b.restaurant} - ` : ""}
                {b.name}
                {!b.in_this_zone && b.zone_name && <span className="text-xs text-black/60"> ({t("zones.usesZone", { name: b.zone_name })})</span>}
              </span>
            </label>
          </li>
        ))}
      </ul>
      <button
        type="button"
        className={button}
        disabled={pending}
        onClick={() =>
          start(async () => {
            const r = await setZoneBranches({ zoneId: zone.id, branchIds: [...chosen] });
            setResult({ ok: r.ok, text: r.message });
            if (r.ok) router.refresh();
          })
        }
      >
        {t("zones.saveBranches")}
      </button>
      <p className="text-xs text-black/60">{t("zones.branchesHelp")}</p>
      <Status result={result} />
    </div>
  );
}

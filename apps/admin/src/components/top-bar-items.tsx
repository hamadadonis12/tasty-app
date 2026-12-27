"use client";

import { useTransition } from "react";

import { useT } from "@/components/i18n-provider";
import { Popover } from "@/components/menus";
import { chooseCity } from "@/lib/shell-actions";

type Overall = "operational" | "degraded" | "partial_outage" | "major_outage" | "maintenance" | string;

const STATUS: Record<string, { box: string; dot: string; key: "status.running" | "status.degraded" | "status.outage" | "status.maintenance" }> = {
  operational: { box: "bg-[var(--k-good-bg)] text-[var(--k-good-text)]", dot: "bg-[#2da44e] shadow-[0_0_0_3px_rgba(45,164,78,0.25)]", key: "status.running" },
  degraded: { box: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]", dot: "bg-[#e0a100] shadow-[0_0_0_3px_rgba(224,161,0,0.25)]", key: "status.degraded" },
  partial_outage: { box: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]", dot: "bg-[#b3261e] shadow-[0_0_0_3px_rgba(179,38,30,0.25)]", key: "status.outage" },
  major_outage: { box: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]", dot: "bg-[#b3261e] shadow-[0_0_0_3px_rgba(179,38,30,0.25)]", key: "status.outage" },
  maintenance: { box: "bg-[#e3eefb] text-[var(--k-info-text)]", dot: "bg-[#2f6fc4] shadow-[0_0_0_3px_rgba(47,111,196,0.25)]", key: "status.maintenance" },
};

/** "All systems running", or what is not, from the status page. Links to it for those who may open it. */
export function SystemStatus({ overall, href }: { overall: Overall | null; href: string | null }) {
  const t = useT();
  if (overall === null) return null;
  const look = STATUS[overall] ?? STATUS.degraded!;
  const body = (
    <>
      <span aria-hidden="true" className={`h-2 w-2 shrink-0 rounded-full ${look.dot}`} />
      <span className="max-lg:sr-only">{t(look.key)}</span>
    </>
  );
  const box = `inline-flex h-9 items-center gap-2 rounded-full px-3 text-xs font-bold ${look.box}`;
  return href ? (
    <a href={href} className={box} title={t(look.key)}>
      {body}
    </a>
  ) : (
    <span role="status" className={box} title={t(look.key)}>
      {body}
    </span>
  );
}

/** "Kinshasa ▾": which city the console shows. One city only: shown, nothing to choose. */
export function CitySwitcher({
  cities,
  city,
  allAllowed,
}: {
  cities: { id: string; name: string }[];
  city: string | null;
  allAllowed: boolean;
}) {
  const t = useT();
  const [pending, start] = useTransition();
  // One city on the platform: its name, not "All cities".
  const current = cities.find((c) => c.id === city)?.name ?? (allAllowed && cities.length > 1 ? t("city.all") : (cities[0]?.name ?? ""));
  if (cities.length === 0) return null;
  const choices = [...(allAllowed && cities.length > 1 ? [{ id: "", name: t("city.all") }] : []), ...cities];

  return (
    <Popover
      label={t("city.choose")}
      width="w-56"
      buttonClassName={`tl-btn-quiet ${pending ? "opacity-60" : ""}`}
      button={
        <>
          <span className="max-w-32 truncate">{current}</span>
          <span aria-hidden="true">▾</span>
        </>
      }
    >
      {(close) => (
        <ul className="m-0 list-none p-0">
          {choices.map((c) => {
            const chosen = (city ?? "") === c.id;
            return (
              <li key={c.id || "all"}>
                <button
                  type="button"
                  aria-pressed={chosen}
                  onClick={() => {
                    close();
                    start(() => chooseCity(c.id));
                  }}
                  className={`flex min-h-10 w-full items-center rounded-[10px] px-2.5 text-left text-[13px] hover:bg-muted ${chosen ? "font-extrabold" : "font-medium"}`}
                >
                  <span className="flex-1 truncate">{c.name}</span>
                  {chosen && <span aria-hidden="true">✓</span>}
                </button>
              </li>
            );
          })}
        </ul>
      )}
    </Popover>
  );
}

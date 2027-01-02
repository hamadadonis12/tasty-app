"use client";

import { useState } from "react";

import { useT } from "@/components/i18n-provider";

type Row = { rings: string; fee: string };

/**
 * Distance bands as rows ("up to 3 rings → 1 500 FC") instead of typed text.
 * The form still sends the same "3: 1500" lines in `distance_bands`, so the
 * save action and its checks are unchanged.
 */
export function BandRows({ defaultBands }: { defaultBands: { up_to_rings: number; fee_centimes: number }[] }) {
  const t = useT();
  const [rows, setRows] = useState<Row[]>(defaultBands.map((b) => ({ rings: String(b.up_to_rings), fee: String(b.fee_centimes / 100) })));
  const value = rows
    .filter((r) => r.rings.trim() !== "" && r.fee.trim() !== "")
    .map((r) => `${r.rings.trim()}: ${r.fee.replace(/\s/g, "")}`)
    .join("\n");
  const cell = "h-10 w-full rounded-lg border border-black/20 bg-white px-3 text-sm tabular-nums";
  const change = (i: number, part: Partial<Row>) => setRows((all) => all.map((r, j) => (j === i ? { ...r, ...part } : r)));

  return (
    <div className="space-y-2">
      <textarea name="distance_bands" value={value} readOnly hidden />
      {rows.length === 0 ? (
        <p className="m-0 text-xs text-black/60">{t("pricing.bandsNone")}</p>
      ) : (
        <div className="space-y-2">
          <div className="grid grid-cols-[1fr_1fr_auto] gap-2 text-xs text-black/60">
            <span>{t("pricing.bandUpTo")}</span>
            <span>{t("pricing.bandFee")}</span>
            <span className="w-16" />
          </div>
          {rows.map((row, i) => (
            <div key={i} className="grid grid-cols-[1fr_1fr_auto] items-center gap-2">
              <input aria-label={t("pricing.bandUpTo")} inputMode="numeric" value={row.rings} onChange={(e) => change(i, { rings: e.target.value })} className={cell} />
              <span className="relative block">
                <input aria-label={t("pricing.bandFee")} inputMode="decimal" value={row.fee} onChange={(e) => change(i, { fee: e.target.value })} className={`${cell} pr-10`} />
                <span aria-hidden="true" className="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs font-bold text-black/50">FC</span>
              </span>
              <button type="button" onClick={() => setRows((all) => all.filter((_, j) => j !== i))} className="h-10 w-16 rounded-lg text-xs font-semibold text-black/60 hover:bg-black/5 hover:text-[#b3261e]">
                {t("pricing.bandRemove")}
              </button>
            </div>
          ))}
        </div>
      )}
      <button type="button" onClick={() => setRows((all) => [...all, { rings: "", fee: "" }])} className="h-9 rounded-lg px-2 text-xs font-semibold text-ink hover:bg-black/5">
        + {t("pricing.bandAdd")}
      </button>
    </div>
  );
}

"use client";

import { useState } from "react";

import { useT } from "@/components/i18n-provider";
import { SideSheet } from "@/components/side-sheet";
import { BUTTON, Pill, type Tone } from "@/components/ui";

/** One statement, already worded and formatted on the server in the reader's language. */
export type StatementRow = {
  id: string;
  number: string;
  period: string;
  orders: number;
  gross: string;
  commission: string;
  adjustments: string;
  cash: string | null;
  /** "23 500 FC to pay" or "1 000 FC owed to TastyLife". */
  net: string;
  owed: boolean;
  status: { tone: Tone; label: string };
  earlier: string | null;
};

/**
 * The weekly statements as a table: sticky header, numbers on the right,
 * and a click on a row opens its side sheet with the sum written out and
 * the downloads.
 */
export function StatementsTable({ rows }: { rows: StatementRow[] }) {
  const t = useT();
  const [openId, setOpenId] = useState<string | null>(null);
  const open = rows.find((r) => r.id === openId) ?? null;
  const anyCash = rows.some((r) => r.cash !== null);

  return (
    <>
      <div className="tl-table-wrap">
        <table className="tl-table">
          <thead>
            <tr>
              <th scope="col">{t("money.col.statement")}</th>
              <th scope="col">{t("money.col.period")}</th>
              <th scope="col" className="num">{t("money.col.orders")}</th>
              <th scope="col" className="num">{t("money.col.sales")}</th>
              <th scope="col" className="num">{t("money.col.commission")}</th>
              {anyCash && <th scope="col" className="num">{t("money.col.cash")}</th>}
              <th scope="col" className="num">{t("money.col.net")}</th>
              <th scope="col">{t("money.col.status")}</th>
              <th scope="col">
                <span className="sr-only">{t("money.col.files")}</span>
              </th>
            </tr>
          </thead>
          <tbody>
            {rows.map((row) => (
              <tr
                key={row.id}
                data-href={`#statement-${row.id}`}
                data-selected={openId === row.id ? "true" : undefined}
                onClick={(event) => {
                  if ((event.target as HTMLElement).closest("a,button")) return;
                  setOpenId(row.id);
                }}
              >
                <td>
                  <button type="button" onClick={() => setOpenId(row.id)} aria-haspopup="dialog" className="whitespace-nowrap rounded-sm text-left font-semibold text-ink underline-offset-2 hover:underline">
                    {row.number}
                  </button>
                  {/* Older orders no earlier statement had are paid here too (QA S1). */}
                  {row.earlier && (
                    <span className="mt-1 block" data-testid="statement-earlier" title={row.earlier}>
                      {/* A short chip keeps the row one line high; the full note is in the statement panel. */}
                      <span aria-hidden="true" className="inline-flex rounded-full bg-black/5 px-2 py-0.5 text-xs font-semibold text-ink-muted">
                        {t("money.earlierShort")}
                      </span>
                      <span className="sr-only">{row.earlier}</span>
                    </span>
                  )}
                </td>
                <td className="whitespace-nowrap text-ink-muted">{row.period}</td>
                <td className="num">{row.orders}</td>
                <td className="num">{row.gross}</td>
                <td className="num text-ink-muted">{row.commission}</td>
                {anyCash && <td className="num text-ink-muted">{row.cash ?? "—"}</td>}
                <td className={`num font-semibold ${row.owed ? "text-danger" : "text-ink"}`}>{row.net}</td>
                <td>
                  <Pill tone={row.status.tone}>{row.status.label}</Pill>
                </td>
                <td className="whitespace-nowrap text-right">
                  <a className="inline-flex min-h-10 items-center rounded-control px-2 text-sm font-medium text-ink-muted hover:bg-muted hover:text-ink" href={`/statements/${row.id}/pdf`}>
                    PDF
                  </a>
                  <a className="inline-flex min-h-10 items-center rounded-control px-2 text-sm font-medium text-ink-muted hover:bg-muted hover:text-ink" href={`/statements/${row.id}/csv`}>
                    CSV
                  </a>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <SideSheet open={open !== null} title={open?.number ?? ""} detail={open?.period} onClose={() => setOpenId(null)}>
        {open && (
          <div className="space-y-5">
            <Pill tone={open.status.tone}>{open.status.label}</Pill>
            <dl className="divide-y divide-line rounded-control border border-line text-sm">
              <Line label={t("money.col.orders")} value={String(open.orders)} />
              <Line label={t("money.col.sales")} value={open.gross} />
              <Line label={t("money.minusCommission")} value={open.commission} />
              <Line label={t("money.plusAdjustments")} value={open.adjustments} />
              {open.cash && <Line label={t("money.minusCash")} value={open.cash} />}
              <Line label={open.owed ? t("money.youOwe") : t("money.youReceive")} value={open.net} strong />
            </dl>
            {open.earlier && <p className="text-sm text-ink-muted">{open.earlier}</p>}
            <div className="flex gap-2">
              <a className={BUTTON.secondary} href={`/statements/${open.id}/pdf`}>
                {t("money.downloadPdf")}
              </a>
              <a className={BUTTON.secondary} href={`/statements/${open.id}/csv`}>
                {t("money.downloadCsv")}
              </a>
            </div>
          </div>
        )}
      </SideSheet>
    </>
  );
}

function Line({ label, value, strong = false }: { label: string; value: string; strong?: boolean }) {
  return (
    <div className="flex items-baseline justify-between gap-4 px-3 py-2.5">
      <dt className={strong ? "font-semibold text-ink" : "text-ink-muted"}>{label}</dt>
      <dd className={`tabular-nums ${strong ? "font-semibold text-ink" : "text-ink"}`}>{value}</dd>
    </div>
  );
}

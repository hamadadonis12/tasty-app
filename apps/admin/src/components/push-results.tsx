"use client";

import { useLocale, useT } from "@/components/i18n-provider";
import { Pill, Table } from "@/components/ui";
import { shortDateTime } from "@/lib/format";
import type { PushResultRow } from "@/lib/push-types";
import { reasonKey } from "@/lib/push-words";

const TONE = { delivered: "good", unregistered: "warn", failed: "bad", expired: "neutral" } as const;

/**
 * What happened to pushes on each phone, with the reason in plain words.
 * Firebase's own text is kept underneath for whoever fixes the setup.
 */
export function PushResults({ rows }: { rows: PushResultRow[] }) {
  const t = useT();
  const locale = useLocale();

  if (rows.length === 0) return <p className="text-sm text-black/60">{t("push.results.none")}</p>;

  return (
    <Table
      head={
        <tr>
          <th className="py-2 pr-3">{t("push.results.when")}</th>
          <th className="py-2 pr-3">{t("push.results.phone")}</th>
          <th className="py-2 pr-3">{t("push.results.outcome")}</th>
          <th className="py-2 pr-3">{t("push.results.why")}</th>
        </tr>
      }
    >
      {rows.map((r, i) => {
        const why = reasonKey(r.reason);
        return (
          <tr key={`${r.notification_id}-${i}`} className="align-top">
            <td className="py-2 pr-3 text-black/60">{shortDateTime(r.at, locale)}</td>
            <td className="py-2 pr-3 text-xs">
              {t(r.app === "driver" ? "push.app.driver" : "push.app.customer")} · {r.platform ?? "—"}
              <span className="block text-black/60">{r.service}</span>
            </td>
            <td className="py-2 pr-3">
              <Pill tone={TONE[r.status]}>{t(`push.status.${r.status}`)}</Pill>
            </td>
            <td className="py-2 pr-3 text-xs">
              {why ? t(why) : "—"}
              {r.error && r.reason !== null && <span className="block break-all text-black/55">{r.error}</span>}
            </td>
          </tr>
        );
      })}
    </Table>
  );
}

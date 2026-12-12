import Link from "next/link";

import { ActionForm } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Pill, Stat, StatRow, Table } from "@/components/ui";
import { campaignAction, testCampaign } from "@/lib/advanced-actions";
import type { CampaignDetail, CampaignResults } from "@/lib/advanced-types";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import type { Translator } from "@/lib/i18n/translate";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentUser } from "@/lib/session";

export const dynamic = "force-dynamic";

/**
 * One campaign (close-out): what it says, to whom and when, its results per
 * A/B variant (sent, delivered, opened, ordered within 24 hours), and the
 * steps: test send to the staff list, launch, pause, resume, cancel.
 */
export default async function CampaignPage({ params }: { params: Promise<{ campaign: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { campaign: id } = await params;
  const canSend = ((await currentUser())?.permissions ?? []).includes("admin.broadcast.send");

  let c: CampaignDetail;
  try {
    c = await api<CampaignDetail>(`/admin/marketing/campaigns/${id}`);
  } catch (error) {
    return <LoadFailure what={t("mkt.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const actions: ("launch" | "pause" | "resume" | "cancel")[] = {
    draft: ["launch", "cancel"],
    scheduled: ["cancel"],
    running: ["pause", "cancel"],
    paused: ["resume", "cancel"],
    completed: [],
    cancelled: [],
  }[c.status] as ("launch" | "pause" | "resume" | "cancel")[];

  return (
    <>
      <p className="text-sm">
        <Link href="/marketing" className="underline">
          {t("mkt.back")}
        </Link>
      </p>
      <h1 className="text-xl font-semibold">
        {c.name} <Pill>{t(`mkt.status_${c.status}`)}</Pill>
      </h1>

      <StatRow>
        <Stat label={t("mkt.sent")} value={String(c.results.sent)} hint={t("mkt.waitingCapped", { waiting: c.results.waiting, capped: c.results.capped })} />
        <Stat label={t("mkt.delivered")} value={String(c.results.delivered)} hint={percent(c.results.delivered, c.results.sent)} />
        <Stat label={t("mkt.opened")} value={String(c.results.opened)} hint={percent(c.results.opened, c.results.sent)} />
        <Stat label={t("mkt.ordered")} value={String(c.results.ordered_24h ?? 0)} hint={percent(c.results.ordered_24h ?? 0, c.results.sent)} />
      </StatRow>

      <Card title={t("mkt.steps")}>
        <div className="flex flex-wrap items-start gap-3">
          <ActionForm action={testCampaign} submitLabel={t("mkt.sendTest")} tone="quiet">
            <input type="hidden" name="campaign" value={c.id} />
          </ActionForm>
          {actions
            .filter((a) => canSend || (a !== "launch" && a !== "resume"))
            .map((a) => (
              <ActionForm key={a} action={campaignAction} submitLabel={t(`mkt.action_${a}`)} tone={a === "cancel" ? "danger" : "primary"}>
                <input type="hidden" name="campaign" value={c.id} />
                <input type="hidden" name="action" value={a} />
              </ActionForm>
            ))}
        </div>
        {!canSend && <p className="mt-2 text-xs text-black/55">{t("mkt.needSendPermission")}</p>}
      </Card>

      <Card title={t("mkt.variants")}>
        <Table
          head={
            <tr>
              <th className="py-2 pr-3">{t("mkt.variant")}</th>
              <th className="py-2 pr-3">{t("mkt.text")}</th>
              <th className="py-2 pr-3">{t("mkt.results")}</th>
            </tr>
          }
        >
          {c.variants.map((v) => (
            <tr key={v.code} className="align-top">
              <td className="py-2 pr-3 font-medium">
                {v.code} · {v.split_percent}%
              </td>
              <td className="py-2 pr-3 text-xs">
                <span className="block font-medium">EN: {v.title_en}</span>
                <span className="block text-black/60">{v.body_en}</span>
                <span className="mt-1 block font-medium">FR: {v.title_fr}</span>
                <span className="block text-black/60">{v.body_fr}</span>
              </td>
              <td className="py-2 pr-3 text-xs tabular-nums">{v.results && <ResultLines t={t} r={v.results} />}</td>
            </tr>
          ))}
        </Table>
      </Card>

      <Card title={t("mkt.details")}>
        <dl className="grid gap-2 text-sm md:grid-cols-2">
          <Detail label={t("mkt.segment")} value={c.segment?.name ?? t("mkt.everyone")} />
          <Detail label={t("mkt.type")} value={t(`mkt.type_${c.type}`)} />
          {c.trigger && <Detail label={t("mkt.trigger")} value={t(`mkt.trigger_${c.trigger}`)} />}
          <Detail label={t("mkt.sendAt")} value={c.send_at ? shortDateTime(c.send_at, locale) : t("mkt.now")} />
          {c.next_run_at && <Detail label={t("mkt.nextRun")} value={shortDateTime(c.next_run_at, locale)} />}
          <Detail label={t("mkt.channels")} value={[c.channels.push && t("mkt.push"), c.channels.inbox && t("mkt.inbox"), c.channels.sms && t("mkt.sms")].filter(Boolean).join(", ")} />
          <Detail label={t("mkt.quietHours")} value={c.respect_quiet_hours ? `${clock(c.quiet_start)}–${clock(c.quiet_end)}` : t("mkt.off")} />
          <Detail label={t("mkt.frequencyCap")} value={String(c.frequency_cap)} />
          {c.deep_link && <Detail label={t("mkt.linkType")} value={`${c.deep_link.type}: ${c.deep_link.target ?? ""}`} />}
          {c.image_url && <Detail label={t("mkt.image")} value={c.image_url} />}
        </dl>
      </Card>

      {c.runs.length > 0 && (
        <Card title={t("mkt.runs")}>
          <ul className="space-y-1 text-sm">
            {c.runs.map((r) => (
              <li key={r.id}>
                {shortDateTime(r.started_at, locale)} · {t("mkt.runLine", { audience: r.audience, status: r.status })}
              </li>
            ))}
          </ul>
        </Card>
      )}
    </>
  );
}

function ResultLines({ t, r }: { t: Translator; r: CampaignResults }) {
  return (
    <>
      <span className="block">{t("mkt.resultsLine", { sent: r.sent, delivered: r.delivered, opened: r.opened })}</span>
      <span className="block">{t("mkt.orderedLine", { customers: r.ordered_24h ?? 0, orders: r.orders_24h ?? 0 })}</span>
      {Object.entries(r.order_totals_24h ?? {}).map(([currency, total]) => (
        <span key={currency} className="block">
          {money(total, currency)}
        </span>
      ))}
    </>
  );
}

function Detail({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <dt className="text-xs text-black/60">{label}</dt>
      <dd className="break-words">{value}</dd>
    </div>
  );
}

function percent(part: number, whole: number): string {
  return whole > 0 ? `${Math.round((part / whole) * 100)}%` : "—";
}

function clock(minutes: number): string {
  return `${String(Math.floor(minutes / 60)).padStart(2, "0")}:${String(minutes % 60).padStart(2, "0")}`;
}

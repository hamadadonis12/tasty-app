import Link from "next/link";

import { ActionForm, Choice, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { HomeRowsEditor } from "@/components/home-rows-editor";
import { SegmentBuilder } from "@/components/segment-builder";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { addTestRecipient, archiveSegment, createCampaign, removeTestRecipient } from "@/lib/advanced-actions";
import { addCampaignTemplate } from "@/lib/push-actions";
import type { CampaignTemplate } from "@/lib/push-types";
import type { Campaign, Option, Segment, TestRecipient } from "@/lib/advanced-types";
import { ApiError, api, apiPage, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { City, LoyaltyTier } from "@/lib/operations-types";
import { PageHeader, ActionPanel } from "@/components/page";
import { MoreLanguages } from "@/components/more-languages";

export const dynamic = "force-dynamic";

const TONE = { draft: "neutral", scheduled: "info", running: "good", paused: "warn", completed: "neutral", cancelled: "bad" } as const;

/**
 * Marketing (close-out): customer segments with a live count, campaigns by
 * push, inbox and (when set up) SMS, and the staff test list. Each campaign
 * has its own page with its results.
 */
export default async function MarketingPage() {
  const t = await getT();
  const locale = await getLocale();

  let segments: Segment[];
  let campaigns: Campaign[];
  let testers: TestRecipient[];
  let cities: Option[] = [];
  // Delivery zones by city, for the segment's zone rule.
  let zones: { city: string; zones: Option[] }[] = [];
  let cuisines: Option[] = [];
  let tiers: { code: string; name: string }[] = [];
  // Ready-made automatic campaigns; the page still opens without them.
  let templates: CampaignTemplate[] = [];
  try {
    let rawCities: City[];
    let rawCuisines: { id: string; name_en: string; name_fr: string }[];
    let rawTiers: LoyaltyTier[];
    [segments, { items: campaigns }, testers, rawCities, rawCuisines, rawTiers, templates] = await Promise.all([
      api<Segment[]>("/admin/marketing/segments"),
      apiPage<Campaign>("/admin/marketing/campaigns?per_page=50"),
      api<TestRecipient[]>("/admin/marketing/test-recipients"),
      api<City[]>("/admin/cities").catch(() => []),
      api<{ id: string; name_en: string; name_fr: string }[]>("/admin/catalogue/cuisines").catch(() => []),
      api<LoyaltyTier[]>("/admin/loyalty-tiers").catch(() => []),
      api<CampaignTemplate[]>("/admin/marketing/templates").catch(() => []),
    ]);
    cities = rawCities.map((c) => ({ id: c.id, name: c.name }));
    zones = rawCities.map((c) => ({ city: c.name, zones: (c.zones ?? []).map((z) => ({ id: z.id, name: z.active ? z.name : `${z.name} (${t("mkt.zoneOff")})` })) }));
    cuisines = rawCuisines.map((c) => ({ id: c.id, name: locale === "en" ? c.name_en : c.name_fr }));
    tiers = rawTiers.map((x) => ({ code: x.code, name: locale === "en" ? x.name_en : x.name_fr }));
  } catch (error) {
    return <LoadFailure what={t("mkt.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  // Only for staff who may change app settings; the page opens without it.
  const homeRows = await api<{ settings: { home_rows?: { key: string; on: boolean }[] } }>("/admin/app-settings")
    .then((r) => r.settings.home_rows ?? null)
    .catch(() => null);

  return (
    <>
      <PageHeader title={t("mkt.title")} description={t("desc.marketing")}  actions={<div className="flex flex-wrap gap-2"><ActionPanel primary label={t("mkt.newCampaign")} title={t("mkt.newCampaign")}>
        <ActionForm action={createCampaign} submitLabel={t("mkt.saveDraft")} className="grid gap-3 text-sm md:grid-cols-3">
          <Field label={t("mkt.campaignName")} name="name" required />
          <Choice
            label={t("mkt.type")}
            name="type"
            options={[
              { value: "one_off", label: t("mkt.type_one_off") },
              { value: "recurring", label: t("mkt.type_recurring") },
              { value: "automated", label: t("mkt.type_automated") },
            ]}
          />
          <Choice label={t("mkt.segment")} name="segment_id" options={[{ value: "", label: t("mkt.everyone") }, ...segments.map((s) => ({ value: s.id, label: s.name }))]} />
          <Field label={t("mkt.sendAt")} name="send_at" type="datetime-local" />
          <Choice label={t("mkt.recurrence")} name="recurrence" options={[{ value: "daily", label: t("mkt.recurrence_daily") }, { value: "weekly", label: t("mkt.recurrence_weekly") }]} />
          <Field label={t("mkt.recurrenceEnds")} name="recurrence_ends_at" type="datetime-local" />
          <Choice
            label={t("mkt.trigger")}
            name="trigger"
            options={(["abandoned_bag", "first_order", "win_back", "birthday"] as const).map((x) => ({ value: x, label: t(`mkt.trigger_${x}`) }))}
          />
          <Field label={t("mkt.triggerDelay")} name="trigger_delay" type="number" />
          <Field label={t("mkt.frequencyCap")} name="frequency_cap" type="number" defaultValue={3} />
          <fieldset className="flex flex-wrap items-center gap-3 text-xs md:col-span-3">
            <legend className="text-black/65">{t("mkt.channels")}</legend>
            <label className="flex items-center gap-1">
              <input type="checkbox" name="channel_push" defaultChecked /> {t("mkt.push")}
            </label>
            <label className="flex items-center gap-1">
              <input type="checkbox" name="channel_inbox" defaultChecked /> {t("mkt.inbox")}
            </label>
            <label className="flex items-center gap-1">
              <input type="checkbox" name="channel_sms" /> {t("mkt.sms")}
            </label>
            <label className="flex items-center gap-1">
              <input type="checkbox" name="respect_quiet_hours" defaultChecked /> {t("mkt.quietHours")}
            </label>
            <Field label={t("mkt.quietStart")} name="quiet_start" type="time" defaultValue="21:00" />
            <Field label={t("mkt.quietEnd")} name="quiet_end" type="time" defaultValue="08:00" />
          </fieldset>
          <Field label={t("mkt.image")} name="image_url" placeholder="https://" />
          <Choice
            label={t("mkt.linkType")}
            name="deep_link_type"
            options={[{ value: "", label: t("mkt.noLink") }, ...(["restaurant", "dish", "offer", "screen"] as const).map((x) => ({ value: x, label: t(`mkt.link_${x}`) }))]}
          />
          <Field label={t("mkt.linkTarget")} name="deep_link_target" />
          {(["A", "B"] as const).map((code) => (
            <fieldset key={code} className="grid gap-2 rounded-xl border border-black/10 p-3 md:col-span-3 md:grid-cols-5">
              <legend className="px-1 text-xs font-semibold">{t(code === "A" ? "mkt.variantA" : "mkt.variantB")}</legend>
              <Field label={t("mkt.share")} name={`split_${code}`} type="number" defaultValue={code === "A" ? 100 : 0} />
              <Field label={t("mkt.titleEn")} name={`title_en_${code}`} required={code === "A"} placeholder="Hi {first_name}" />
              <Field label={t("mkt.bodyEn")} name={`body_en_${code}`} required={code === "A"} />
              <Field label={t("mkt.titleFr")} name={`title_fr_${code}`} required={code === "A"} placeholder="Bonjour {first_name}" />
              <Field label={t("mkt.bodyFr")} name={`body_fr_${code}`} required={code === "A"} />
              <MoreLanguages
                suffix={`_${code}`}
                className="md:col-span-5"
                fields={[
                  { name: "title", label: t("moreLanguages.title"), maxLength: 80 },
                  { name: "body", label: t("moreLanguages.body"), maxLength: 240 },
                ]}
              />
            </fieldset>
          ))}
        </ActionForm>
        <p className="mt-2 text-xs text-black/55">{t("mkt.campaignExplain")}</p>
      </ActionPanel>
<ActionPanel label={t("mkt.newSegment")} title={t("mkt.newSegment")}>
        <SegmentBuilder cities={cities} cuisines={cuisines} tiers={tiers} zones={zones} />
      </ActionPanel></div>} />

      {homeRows && (
        <Card title={t("homeRows.title")} description={t("homeRows.intro")}>
          <HomeRowsEditor initial={homeRows} />
        </Card>
      )}

      <Card title={t("mkt.campaigns")}>
        {campaigns.length === 0 ? (
          <Empty title={t("mkt.noCampaigns")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("mkt.campaign")}</th>
                <th className="py-2 pr-3">{t("mkt.when")}</th>
                <th className="py-2 pr-3">{t("mkt.results")}</th>
              </tr>
            }
          >
            {campaigns.map((c) => (
              <tr key={c.id} className="align-top">
                <td className="py-2 pr-3">
                  <Link href={`/marketing/${c.id}`} className="font-medium underline">
                    {c.name}
                  </Link>{" "}
                  <Pill tone={TONE[c.status]}>{t(`mkt.status_${c.status}`)}</Pill>
                  <span className="block text-xs text-black/60">{c.segment?.name ?? t("mkt.everyone")}</span>
                </td>
                <td className="py-2 pr-3 text-xs">
                  {c.type === "automated" && c.trigger ? t(`mkt.trigger_${c.trigger}`) : c.type === "recurring" ? t(`mkt.recurrence_${c.recurrence ?? "daily"}`) : c.send_at ? shortDateTime(c.send_at, locale) : t("mkt.now")}
                  {c.next_run_at && <span className="block">{t("mkt.next", { date: shortDateTime(c.next_run_at, locale) })}</span>}
                </td>
                <td className="py-2 pr-3 text-xs tabular-nums">
                  {c.totals ? t("mkt.resultsLine", { sent: c.totals.sent, delivered: c.totals.delivered, opened: c.totals.opened }) : "—"}
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

      {templates.length > 0 && (
        <Card title={t("mkt.templates")} description={t("mkt.templatesIntro")}>
          <ul className="grid gap-3 md:grid-cols-2 [&>*]:min-w-0">
            {templates.map((x) => (
              <li key={x.key} className="rounded-xl border border-line p-3 text-sm">
                <p className="font-medium">
                  {t(`mkt.template_${x.key}`)}{" "}
                  {x.campaign ? <Pill tone={TONE[x.campaign.status as keyof typeof TONE] ?? "neutral"}>{t(`mkt.status_${x.campaign.status as keyof typeof TONE}`)}</Pill> : <Pill>{t("mkt.templateOff")}</Pill>}
                </p>
                <p className="text-xs text-black/60">{t(`mkt.template_${x.key}_when`)}</p>
                <p className="mt-2 text-xs">
                  <span className="font-medium">{locale === "en" ? x.title_en : x.title_fr}</span>
                  <span className="block text-black/65">{locale === "en" ? x.body_en : x.body_fr}</span>
                </p>
                <div className="mt-2">
                  {x.campaign ? (
                    <Link href={`/marketing/${x.campaign.id}`} className="text-xs font-medium underline">
                      {t(x.campaign.status === "draft" ? "mkt.templateReview" : "mkt.templateOpen")}
                    </Link>
                  ) : (
                    <ActionForm action={addCampaignTemplate} submitLabel={t("mkt.templateAdd")} tone="quiet">
                      <input type="hidden" name="template" value={x.key} />
                    </ActionForm>
                  )}
                </div>
              </li>
            ))}
          </ul>
        </Card>
      )}


      <Card title={t("mkt.segments")}>
        {segments.length === 0 ? (
          <Empty title={t("mkt.noSegments")} />
        ) : (
          <ul className="space-y-3">
            {segments.map((s) => (
              <li key={s.id} className="rounded-xl border border-black/10 p-3">
                <details>
                  <summary className="cursor-pointer text-sm font-medium">{s.name}</summary>
                  <div className="mt-3 space-y-3">
                    <SegmentBuilder segment={s} cities={cities} cuisines={cuisines} tiers={tiers} zones={zones} />
                    <ActionForm action={archiveSegment} submitLabel={t("mkt.archiveSegment")} tone="quiet">
                      <input type="hidden" name="segment" value={s.id} />
                    </ActionForm>
                  </div>
                </details>
              </li>
            ))}
          </ul>
        )}
      </Card>


      <Card title={t("mkt.testList")}>
        {testers.length > 0 && (
          <ul className="mb-3 space-y-1 text-sm">
            {testers.map((r) => (
              <li key={r.id} className="flex items-center gap-3">
                {r.name ?? `#${r.id}`}
                <ActionForm action={removeTestRecipient} submitLabel={t("mkt.remove")} tone="quiet">
                  <input type="hidden" name="recipient" value={r.id} />
                </ActionForm>
              </li>
            ))}
          </ul>
        )}
        <ActionForm action={addTestRecipient} submitLabel={t("mkt.addTester")}>
          <Field label={t("mkt.staffPhone")} name="phone" required placeholder="+243…" />
        </ActionForm>
        <p className="mt-2 text-xs text-black/55">{t("mkt.testExplain")}</p>
      </Card>
    </>
  );
}

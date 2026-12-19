import Link from "next/link";

import { ActionForm, Choice, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { ApiError, api, apiPage, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { codeLabel } from "@/lib/labels";
import { saveArticle, saveTargets } from "@/lib/operations-actions";
import type { HelpArticle, SupportCase, SupportSetup } from "@/lib/operations-types";
import { PageHeader, ViewTabs } from "@/components/page";
import { MoreLanguages } from "@/components/more-languages";

export const dynamic = "force-dynamic";

const PRIORITY_TONE = { urgent: "bad", high: "warn", normal: "info", low: "neutral" } as const;
const CATEGORIES = ["orders", "delivery", "payments", "account", "rewards", "other"] as const;

/**
 * Support cases with their targets, teams, and the help articles the
 * customer app shows (audit G-129).
 */
export default async function SupportPage({ searchParams }: { searchParams: Promise<{ view?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const view = (await searchParams).view;
  const query = view === "breached" ? "?breached=1&status=unresolved" : view === "all" ? "" : "?status=unresolved";
  let cases: SupportCase[];
  let setup: SupportSetup;
  let articles: HelpArticle[];

  try {
    [{ items: cases }, setup, articles] = await Promise.all([
      apiPage<SupportCase>(`/admin/support/cases${query}`),
      api<SupportSetup>("/admin/support/teams"),
      api<HelpArticle[]>("/admin/help-articles"),
    ]);
  } catch (error) {
    return <LoadFailure what={t("ops.support")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const target = (priority: string) => setup.targets.find((x) => x.priority === priority);

  return (
    <>
      <PageHeader title={t("ops.support")} description={t("desc.support")} />

      <Card
        title={t("ops.cases")}
        action={
          <ViewTabs
            label={t("ops.cases")}
            items={[
              { href: "/support", label: t("ops.unresolved"), current: view !== "breached" && view !== "all" },
              { href: "/support?view=breached", label: t("ops.missedTargets"), current: view === "breached" },
              { href: "/support?view=all", label: t("ops.all"), current: view === "all" },
            ]}
          />
        }
      >
        {cases.length === 0 ? (
          <Empty title={t("ops.noCases")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ops.case")}</th>
                <th className="py-2 pr-3">{t("ops.priority")}</th>
                <th className="py-2 pr-3">{t("ops.team")}</th>
                <th className="py-2 pr-3">{t("ops.answerBy")}</th>
                <th className="py-2 pr-3">{t("ops.status")}</th>
              </tr>
            }
          >
            {cases.map((c) => (
              <tr key={c.id} className="align-top">
                <td className="py-2 pr-3">
                  <Link className="underline" href={`/support/${c.id}`}>{c.reference}</Link>
                  <span className="block text-xs text-black/55">{codeLabel(t, "supportTopic", c.topic_code)}{c.order_reference ? ` · ${c.order_reference}` : ""}</span>
                </td>
                <td className="py-2 pr-3"><Pill tone={PRIORITY_TONE[c.priority]}>{t(`ops.priorityName.${c.priority}`)}</Pill></td>
                <td className="py-2 pr-3">{c.team ?? "—"}{c.assignee ? ` · ${c.assignee}` : ""}</td>
                <td className="py-2 pr-3">
                  {shortDateTime(c.respond_by, locale)}
                  {(c.response_breached || c.resolution_breached) && <span className="block"><Pill tone="bad">{t("ops.targetMissed")}</Pill></span>}
                </td>
                <td className="py-2 pr-3">{t(`ops.caseStatus.${c.status}`)}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

      <div className="grid gap-4 lg:grid-cols-2 [&>*]:min-w-0">
        <Card title={t("ops.targets")}>
          <ActionForm action={saveTargets} submitLabel={t("common.save")} className="grid grid-cols-3 items-end gap-2 text-sm">
            {(["urgent", "high", "normal", "low"] as const).map((p) => (
              <div key={p} className="contents">
                <span className="text-xs font-semibold">{t(`ops.priorityName.${p}`)}</span>
                <Field label={t("ops.answerMinutes")} name={`${p}_response`} type="number" defaultValue={target(p)?.response_minutes} />
                <Field label={t("ops.resolveMinutes")} name={`${p}_resolution`} type="number" defaultValue={target(p)?.resolution_minutes} />
              </div>
            ))}
          </ActionForm>
        </Card>

        <Card title={t("ops.teams")}>
          <ul className="space-y-1 text-sm">
            {setup.teams.map((team) => (
              <li key={team.id}>
                <span className="font-medium">{team.name}</span>{" "}
                <span className="text-black/60">{team.members.map((m) => m.name).join(", ") || t("ops.noMembers")}</span>
              </li>
            ))}
          </ul>
        </Card>
      </div>

      <Card title={t("ops.helpArticles")}>
        <p className="mb-2 text-xs text-black/65">{t("ops.helpArticlesNote")}</p>
        <div className="space-y-4">
          {[...articles, null].map((a) => (
            <ActionForm key={a?.id ?? "new"} action={saveArticle} submitLabel={a ? t("common.save") : t("ops.create")} className="grid gap-2 border-t border-black/10 pt-3 text-sm sm:grid-cols-2">
              <input type="hidden" name="article" value={a?.id ?? ""} />
              <Field label={t("ops.slug")} name="slug" defaultValue={a?.slug} required />
              <Choice label={t("ops.category")} name="category" defaultValue={a?.category ?? "orders"} options={CATEGORIES.map((c) => ({ value: c, label: c }))} />
              <Field label={t("ops.titleEn")} name="title_en" defaultValue={a?.title_en} required />
              <Field label={t("ops.titleFr")} name="title_fr" defaultValue={a?.title_fr} required />
              <label className="flex flex-col text-xs">
                <span className="text-black/65">{t("ops.bodyEn")}</span>
                <textarea name="body_en" defaultValue={a?.body_en} required rows={3} className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
              </label>
              <label className="flex flex-col text-xs">
                <span className="text-black/65">{t("ops.bodyFr")}</span>
                <textarea name="body_fr" defaultValue={a?.body_fr} required rows={3} className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
              </label>
              <MoreLanguages record={a} fields={[{ name: "title", label: t("moreLanguages.title"), maxLength: 160 }, { name: "body", label: t("moreLanguages.body"), multiline: true }]} />
              <label className="flex items-center gap-1 text-xs">
                <input type="checkbox" name="published" defaultChecked={a?.published ?? false} /> {t("ops.published")}
              </label>
            </ActionForm>
          ))}
        </div>
      </Card>
    </>
  );
}

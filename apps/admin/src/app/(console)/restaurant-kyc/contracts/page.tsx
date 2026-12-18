import { ActionForm, Choice, Field } from "@/components/action-form";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";

import { draftContract, publishContract } from "../actions";
import { percent, type Contract } from "../types";
import { PageHeader, ActionPanel } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * Restaurant contract versions (close-out A5). A version states the text,
 * TastyLife's commission and the payout terms; it is for every restaurant,
 * or for one whose terms were negotiated. Publishing puts it in force: the
 * restaurants it covers are emailed and must accept it before going live.
 * Published versions are never changed; a correction is a new version. The
 * text itself comes from the lawyer.
 */
export default async function ContractsPage() {
  const t = await getT();
  const locale = await getLocale();

  let rows: Contract[];

  try {
    ({ items: rows } = await apiPage<Contract>("/admin/restaurant-kyc/contracts"));
  } catch (error) {
    return <LoadFailure what={t("rkyc.contracts")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader
        title={t("rkyc.contracts")}
        breadcrumbs={[{ label: t("rkyc.title"), href: "/restaurant-kyc" }]}
        description={t("rkyc.contractsIntro")}
       actions={<ActionPanel primary label={t("rkyc.newVersion")} title={t("rkyc.newVersion")}>
        <ActionForm action={draftContract} submitLabel={t("rkyc.saveDraft")} className="grid gap-3 text-sm sm:grid-cols-2">
          <Field label={t("rkyc.version")} name="version" required placeholder="2026-12" />
          <Field label={t("rkyc.contractTitle")} name="title" required />
          <Field label={t("rkyc.commissionPercent")} name="commission" required placeholder="15" />
          <Choice
            label={t("rkyc.language")}
            name="language"
            defaultValue="fr"
            options={[
              { value: "fr", label: "Français" },
              { value: "en", label: "English" },
              { value: "ln", label: "Lingala" },
            ]}
          />
          <Field label={t("rkyc.restaurantId")} name="restaurant_id" placeholder={t("rkyc.restaurantIdHint")} className="sm:col-span-2" />
          <label className="flex flex-col text-xs sm:col-span-2">
            <span className="text-black/65">{t("rkyc.payoutTerms")}</span>
            <textarea name="payout_terms" required rows={3} className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
          </label>
          <label className="flex flex-col text-xs sm:col-span-2">
            <span className="text-black/65">{t("rkyc.body")}</span>
            <textarea name="body" required rows={12} className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
          </label>
        </ActionForm>
      </ActionPanel>} />

      <Card title={t("rkyc.versions")}>
        {rows.length === 0 ? (
          <Empty title={t("rkyc.noVersions")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("rkyc.version")}</th>
                <th className="py-2 pr-3">{t("rkyc.appliesTo")}</th>
                <th className="py-2 pr-3">{t("rkyc.commission")}</th>
                <th className="py-2 pr-3">{t("rkyc.acceptances")}</th>
                <th className="py-2 pr-3">{t("documents.state")}</th>
              </tr>
            }
          >
            {rows.map((c) => (
              <tr key={c.id}>
                <td className="py-2 pr-3">
                  <div className="font-medium">{c.version}</div>
                  <div className="text-xs text-black/65">{c.title}</div>
                </td>
                <td className="py-2 pr-3">{c.restaurant_name ?? t("rkyc.everyRestaurant")}</td>
                <td className="py-2 pr-3">{percent(c.commission_bps)}</td>
                <td className="py-2 pr-3 tabular-nums">{c.acceptances ?? 0}</td>
                <td className="py-2 pr-3">
                  {c.status === "published" ? (
                    <Pill tone="good">{t("rkyc.publishedOn", { date: shortDateTime(c.published_at, locale) })}</Pill>
                  ) : (
                    <ActionForm action={publishContract} submitLabel={t("rkyc.publish")}>
                      <input type="hidden" name="contract" value={c.id} />
                    </ActionForm>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

    </>
  );
}

import { ActionForm, Field } from "@/components/action-form";
import { Card, Empty, Pill } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import { draftAgreement, publishAgreement } from "@/lib/driver-terms-actions";
import type { AgreementVersion } from "@/lib/driver-terms-types";
import { getLocale, getT } from "@/lib/i18n/server";
import { PageHeader, ActionPanel } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * The driver agreement (tracker G-121).
 *
 * Every version of the terms drivers work under: the one in force, earlier
 * ones, and drafts. Publishing a draft puts it in force; from then on a
 * driver who has not accepted it cannot go online, and the driver app shows
 * it to them. A published version is never edited: a correction is a new
 * version.
 */
export default async function AgreementsPage() {
  const t = await getT();
  const locale = await getLocale();

  let versions: AgreementVersion[];
  let meta: Record<string, unknown>;

  try {
    ({ items: versions, meta } = await apiPage<AgreementVersion>("/admin/drivers/agreements"));
  } catch (error) {
    return <LoadFailure what={t("terms.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const drivers = typeof meta.drivers === "number" ? meta.drivers : 0;

  return (
    <>
      <PageHeader
        title={t("terms.title")}
        breadcrumbs={[{ label: t("src_layout.drivers"), href: "/drivers" }]}
        description={<>{typeof meta.version_in_force === "string" ? t("terms.inForce", { version: meta.version_in_force }) : t("terms.noneInForce")}</>}
       actions={<ActionPanel primary label={t("terms.new")} title={t("terms.new")}>
        <ActionForm action={draftAgreement} submitLabel={t("terms.saveDraft")} className="flex flex-col gap-2 text-sm">
          <div className="flex flex-wrap gap-2">
            <Field label={t("terms.version")} name="version" required placeholder="2026-12" />
            <Field label={t("terms.titleField")} name="title" required className="grow" />
          </div>
          <label className="flex flex-col text-xs">
            <span className="text-black/65">{t("terms.body")}</span>
            <textarea name="body" required rows={10} className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
          </label>
          <input type="hidden" name="language" value="fr" />
        </ActionForm>
      </ActionPanel>} />

      <Card title={t("terms.versions")}>
        {versions.length === 0 ? (
          <Empty title={t("terms.none")} />
        ) : (
          <ul className="space-y-4">
            {versions.map((v) => (
              <li key={v.id} className="border-b border-black/10 pb-4 last:border-0">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <p className="font-medium">
                    {v.version} · {v.title}
                  </p>
                  <Pill tone={v.status === "in_force" ? "good" : v.status === "draft" ? "warn" : "neutral"}>{t(`terms.status.${v.status}`)}</Pill>
                </div>
                <p className="text-xs text-black/60">
                  {v.published_at ? t("terms.publishedOn", { date: shortDateTime(v.published_at, locale) }) : t("terms.notPublished")}
                  {v.status !== "draft" && ` · ${t("terms.acceptedBy", { count: v.accepted_count ?? 0, drivers })}`}
                </p>
                <details className="mt-2 text-sm">
                  <summary className="cursor-pointer text-black/70">{t("terms.read")}</summary>
                  <p className="mt-2 whitespace-pre-wrap">{v.body}</p>
                </details>
                {v.status === "draft" && (
                  <div className="mt-2">
                    <ActionForm action={publishAgreement} submitLabel={t("terms.publish")}>
                      <input type="hidden" name="agreement" value={v.id} />
                      <p className="basis-full text-xs text-black/65">{t("terms.publishWarning")}</p>
                    </ActionForm>
                  </div>
                )}
              </li>
            ))}
          </ul>
        )}
      </Card>

    </>
  );
}

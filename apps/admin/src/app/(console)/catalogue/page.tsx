import { ActionForm, Choice, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { ApiError, api, apiPage, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { addCatalogueEntry, moderateRating, renameCatalogueEntry, toggleCatalogueEntry } from "@/lib/operations-actions";
import type { CatalogueEntry, Rating } from "@/lib/operations-types";
import { PageHeader } from "@/components/page";
import { MoreLanguages } from "@/components/more-languages";

export const dynamic = "force-dynamic";

const MODERATION = ["abusive", "personal_information", "not_about_order", "spam", "other"] as const;

/**
 * The cuisines and tags owners choose from, and customers' ratings to
 * moderate (audit G-111).
 */
export default async function CataloguePage() {
  const t = await getT();
  const locale = await getLocale();
  let cuisines: CatalogueEntry[];
  let tags: CatalogueEntry[];
  let ratings: Rating[];

  try {
    [cuisines, tags, { items: ratings }] = await Promise.all([
      api<CatalogueEntry[]>("/admin/catalogue/cuisines"),
      api<CatalogueEntry[]>("/admin/catalogue/tags"),
      apiPage<Rating>("/admin/ratings?with_comment=1"),
    ]);
  } catch (error) {
    return <LoadFailure what={t("ops.catalogue")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const list = (name: "cuisines" | "tags", entries: CatalogueEntry[]) => (
    <Card title={t(name === "cuisines" ? "ops.cuisines" : "ops.tags")}>
      <Table
        head={
          <tr>
            <th className="py-2 pr-3">{t("ops.name")}</th>
            <th className="py-2 pr-3">{t("ops.restaurantsUsing")}</th>
            <th className="py-2 pr-3" />
          </tr>
        }
      >
        {entries.map((e) => (
          <tr key={e.id}>
            <td className="py-2 pr-3">
              {e.name_en} / {e.name_fr} <span className="text-xs text-black/50">{e.code}</span>{" "}
              {!e.active && <Pill tone="warn">{t("ops.inactive")}</Pill>}
              <details className="mt-1 text-xs">
                <summary className="cursor-pointer text-black/60">{t("moreLanguages.editNames")}</summary>
                <ActionForm action={renameCatalogueEntry} submitLabel={t("common.save")} className="mt-2 grid gap-2 sm:grid-cols-2">
                  <input type="hidden" name="list" value={name} />
                  <input type="hidden" name="id" value={e.id} />
                  <Field label={t("ops.nameEn")} name="name_en" defaultValue={e.name_en} required />
                  <Field label={t("ops.nameFr")} name="name_fr" defaultValue={e.name_fr} required />
                  <MoreLanguages record={e} fields={[{ name: "name", label: t("moreLanguages.name"), maxLength: 80 }]} />
                </ActionForm>
              </details>
            </td>
            <td className="py-2 pr-3 tabular-nums">{e.restaurants}</td>
            <td className="py-2 pr-3">
              <ActionForm action={toggleCatalogueEntry} submitLabel={e.active ? t("ops.switchOff") : t("ops.switchOn")} tone="quiet">
                <input type="hidden" name="list" value={name} />
                <input type="hidden" name="id" value={e.id} />
                <input type="hidden" name="active" value={e.active ? "0" : "1"} />
              </ActionForm>
            </td>
          </tr>
        ))}
      </Table>
      <div className="mt-3">
        <ActionForm action={addCatalogueEntry} submitLabel={t("ops.add")}>
          <input type="hidden" name="list" value={name} />
          <Field label={t("ops.nameEn")} name="name_en" required />
          <Field label={t("ops.nameFr")} name="name_fr" required />
          <MoreLanguages fields={[{ name: "name", label: t("moreLanguages.name"), maxLength: 80 }]} />
        </ActionForm>
      </div>
    </Card>
  );

  return (
    <>
      <PageHeader title={t("ops.catalogue")} description={t("desc.catalogue")} />
      <div className="grid gap-4 lg:grid-cols-2 [&>*]:min-w-0">
        {list("cuisines", cuisines)}
        {list("tags", tags)}
      </div>

      <Card title={t("ops.ratingsWithComments")}>
        {ratings.length === 0 ? (
          <Empty title={t("ops.noRatings")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ops.order")}</th>
                <th className="py-2 pr-3">{t("ops.scores")}</th>
                <th className="py-2 pr-3">{t("ops.comment")}</th>
                <th className="py-2 pr-3">{t("ops.moderation")}</th>
              </tr>
            }
          >
            {ratings.map((r) => (
              <tr key={r.id} className="align-top">
                <td className="py-2 pr-3">
                  {r.order_reference}
                  <span className="block text-xs text-black/60">{r.restaurant} · {shortDateTime(r.created_at, locale)}</span>
                </td>
                <td className="py-2 pr-3 tabular-nums">
                  {t("ops.restaurantScore", { score: r.restaurant_score })}
                  {r.driver_score !== null && <span className="block">{t("ops.driverScore", { score: r.driver_score })}</span>}
                </td>
                <td className="py-2 pr-3">{r.comment}</td>
                <td className="py-2 pr-3">
                  {r.status === "hidden" && <Pill tone="warn">{t("ops.hidden")}</Pill>}
                  <ActionForm action={moderateRating} submitLabel={r.status === "hidden" ? t("ops.publish") : t("ops.hide")} tone="quiet">
                    <input type="hidden" name="rating" value={r.id} />
                    <input type="hidden" name="status" value={r.status === "hidden" ? "published" : "hidden"} />
                    {r.status !== "hidden" && (
                      <Choice
                        label={t("ops.why")}
                        name="moderation_code"
                        options={MODERATION.map((code) => ({ value: code, label: t(`ops.moderation.${code}`) }))}
                      />
                    )}
                  </ActionForm>
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}

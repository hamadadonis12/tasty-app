import { Card, Empty, Pill, Table } from "@/components/ui";
import { FeatureOverride } from "@/components/feature-override";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api } from "@/lib/api";
import type { FeatureFlag } from "@/lib/types";
import { getT } from "@/lib/i18n/server";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * Feature switches (audit AP-13). The API always had them; turning one off in
 * an emergency needed a developer and a database command.
 */
export default async function FeaturesPage() {
  const t = await getT();
  let flags: FeatureFlag[];

  try {
    flags = await api<FeatureFlag[]>("/admin/features");
  } catch (error) {
    return <LoadFailure what={t("features.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader title={t("features.title")} description={t("desc.features")} />
      <Card title={t("features.title")}>
        {flags.length === 0 ? (
          <Empty title={t("features.none")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("features.name")}</th>
                <th className="py-2 pr-3">{t("features.rollout")}</th>
                <th className="py-2 pr-3">{t("features.now")}</th>
                <th className="py-2 pr-3">{t("features.change")}</th>
              </tr>
            }
          >
            {flags.map((flag) => (
              <tr key={flag.name} className="align-top">
                <td className="py-2 pr-3">
                  <span className="font-medium">{flag.name}</span>
                  <span className="block text-xs text-black/65">{flag.description}</span>
                </td>
                <td className="py-2 pr-3 tabular-nums">{flag.rollout_percent}%</td>
                <td className="py-2 pr-3">
                  {flag.override === null ? (
                    <Pill tone="info">{t("features.followRollout")}</Pill>
                  ) : flag.override === "on" ? (
                    <Pill tone="good">{t("features.onForAll")}</Pill>
                  ) : (
                    <Pill tone="warn">{t("features.offForAll")}</Pill>
                  )}
                </td>
                <td className="py-2 pr-3">
                  <FeatureOverride feature={flag.name} current={flag.override} />
                  {/* Per city (tracker G-124). */}
                  {(flag.cities ?? []).length > 0 && (
                    <details className="mt-3 text-sm">
                      <summary className="cursor-pointer font-medium">{t("features.byCity")}</summary>
                      <ul className="mt-2 space-y-3">
                        {(flag.cities ?? []).map((city) => (
                          <li key={city.id} className="space-y-1">
                            <div className="flex flex-wrap items-center gap-2">
                              <span className="font-medium">{city.name}</span>
                              <Pill tone={city.active ? "good" : "neutral"}>{city.active ? t("features.isOn") : t("features.isOff")}</Pill>
                              {city.override !== null && <Pill tone="info">{t("features.citySwitch")}</Pill>}
                            </div>
                            <FeatureOverride feature={flag.name} current={city.override} city={city.id} />
                          </li>
                        ))}
                      </ul>
                    </details>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}
        <p className="mt-3 text-xs text-black/65">{t("features.note")}</p>
      </Card>
    </>
  );
}

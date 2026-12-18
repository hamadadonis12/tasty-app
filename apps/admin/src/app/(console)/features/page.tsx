import { Card, Empty, Pill } from "@/components/ui";
import { FeatureSwitch } from "@/components/feature-switch";
import type { MessageKey } from "@/lib/i18n/translate";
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

  const groups: { key: MessageKey; match: (name: string) => boolean }[] = [
    { key: "features.groupPayments", match: (n) => /pay|wallet|money|cash|tip|plus/.test(n) },
    { key: "features.groupDrivers", match: (n) => /driver|fleet|deliver|dispatch|shift|courier/.test(n) },
    { key: "features.groupRestaurants", match: (n) => /restaurant|pos|kitchen|menu|busy/.test(n) },
    { key: "features.groupCustomers", match: () => true },
  ];
  const grouped = groups
    .map((group, index) => ({
      key: group.key,
      flags: flags.filter((f) => group.match(f.name) && groups.slice(0, index).every((g) => !g.match(f.name))),
    }))
    .filter((group) => group.flags.length > 0)
    // The customer app first, as people think of it.
    .sort((a, b) => Number(b.key === "features.groupCustomers") - Number(a.key === "features.groupCustomers"));
  const title = (name: string) => name.replace(/-/g, " ").replace(/^./, (c) => c.toUpperCase());

  return (
    <>
      <PageHeader title={t("features.title")} description={t("desc.features")} />
      {flags.length === 0 ? (
        <Card>
          <Empty title={t("features.none")} />
        </Card>
      ) : (
        <div className="grid items-start gap-5 xl:grid-cols-2">
          {grouped.map((group) => (
            <section key={group.key} aria-labelledby={`group-${group.key}`} className="rounded-2xl border border-line bg-surface px-5 pb-2 pt-4">
              <h2 id={`group-${group.key}`} className="text-base font-semibold text-ink">
                {t(group.key)}
              </h2>
              <div className="divide-y divide-line">
                {group.flags.map((flag) => (
                  <div key={flag.name}>
                    <FeatureSwitch
                      feature={flag.name}
                      title={title(flag.name)}
                      description={flag.description}
                      override={flag.override}
                      rollout={flag.rollout_percent}
                    />
                    {/* Per city (tracker G-124). */}
                    {(flag.cities ?? []).length > 0 && (
                      <details className="-mt-1 pb-3 text-sm">
                        <summary className="cursor-pointer text-xs font-medium text-ink-muted">
                          {t("features.byCity")}
                          {(flag.cities ?? []).some((c) => c.override !== null) && <span className="ml-1 text-brand-text">•</span>}
                        </summary>
                        <ul className="mt-2 space-y-3">
                          {(flag.cities ?? []).map((city) => (
                            <li key={city.id} className="space-y-1 rounded-xl bg-muted p-3">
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
                  </div>
                ))}
              </div>
            </section>
          ))}
        </div>
      )}
      <p className="text-xs text-ink-subtle">{t("features.note")}</p>
    </>
  );
}

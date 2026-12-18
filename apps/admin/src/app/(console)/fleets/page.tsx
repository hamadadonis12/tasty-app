import { DecisionForm } from "@/components/decision-form";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader, ActionPanel } from "@/components/page";
import { Card, Empty, Pill, StatStrip, Table, Who } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import { createFleet } from "@/lib/fleet-actions";
import type { FleetSummary } from "@/lib/fleet-types";
import { getT } from "@/lib/i18n/server";
import type { City } from "@/lib/operations-types";

export const dynamic = "force-dynamic";

const box = "mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm";

/**
 * Fleet partners (docs/fleet/README.md): courier companies whose own drivers
 * deliver TastyLife orders. Each runs its drivers in the fleet portal; here
 * TastyLife creates them, gives them logins and decides which drivers they
 * may use.
 */
export default async function FleetsPage() {
  const t = await getT();
  let fleets: FleetSummary[];
  let cities: City[];

  try {
    [fleets, cities] = await Promise.all([api<FleetSummary[]>("/admin/fleets"), api<City[]>("/admin/cities").catch(() => [])]);
  } catch (error) {
    return <LoadFailure what={t("fleets.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader title={t("fleets.title")} description={t("fleets.intro")}  actions={<ActionPanel primary label={t("fleets.new")} title={t("fleets.new")}>
<p className="mb-3 text-sm text-black/60">{t("fleets.newIntro")}</p>
        <DecisionForm action={createFleet} label={t("fleets.create")} className="grid gap-3 sm:grid-cols-2">
          <label className="text-sm">
            {t("fleets.name")}
            <input name="name" required maxLength={120} className={box} />
          </label>
          <label className="text-sm">
            {t("fleets.city")}
            <select name="city_id" required className={box} defaultValue={cities.find((c) => c.is_default)?.id ?? ""}>
              {cities.map((city) => (
                <option key={city.id} value={city.id}>
                  {city.name}
                </option>
              ))}
            </select>
          </label>
          <label className="text-sm">
            {t("fleets.contactName")}
            <input name="contact_name" maxLength={120} className={box} />
          </label>
          <label className="text-sm">
            {t("fleets.contactPhone")}
            <input name="contact_phone" type="tel" maxLength={32} className={box} />
          </label>
          <label className="text-sm">
            {t("fleets.contactEmail")}
            <input name="contact_email" type="email" maxLength={190} className={box} />
          </label>
          <label className="flex items-center gap-2 self-end text-sm">
            <input type="checkbox" name="require_shift" />
            {t("fleets.requireShift")}
          </label>
          <label className="text-sm">
            {t("fleets.ownerName")}
            <input name="owner_name" required maxLength={120} className={box} />
          </label>
          <label className="text-sm">
            {t("fleets.ownerEmail")}
            <input name="owner_email" type="email" required maxLength={190} className={box} />
          </label>
        </DecisionForm>
      </ActionPanel>} />

      <StatStrip
        label={t("fleets.list")}
        items={[
          { label: t("fleets.title"), value: String(fleets.length) },
          { label: t("fleets.active"), value: String(fleets.filter((f) => f.status === "active").length), tone: "good" },
          { label: t("fleets.drivers"), value: String(fleets.reduce((sum, f) => sum + f.drivers, 0)) },
          { label: t("fleets.online"), value: String(fleets.reduce((sum, f) => sum + f.online_drivers, 0)), tone: "good" },
        ]}
      />

      <Card title={t("fleets.list")} flush>
        {fleets.length === 0 ? (
          <div className="p-6">
            <Empty title={t("fleets.none")} detail={t("fleets.noneDetail")} />
          </div>
        ) : (
          <Table
            caption={t("fleets.list")}
            head={
              <tr>
                <th>{t("fleets.name")}</th>
                <th>{t("fleets.city")}</th>
                <th>{t("fleets.status")}</th>
                <th className="text-right">{t("fleets.drivers")}</th>
                <th className="text-right">{t("fleets.online")}</th>
                <th className="text-right">{t("fleets.logins")}</th>
              </tr>
            }
          >
            {fleets.map((fleet) => (
              <tr key={fleet.id}>
                <td className="py-2.5">
                  <Who name={fleet.name} href={`/fleets/${fleet.id}`} detail={fleet.contact_phone ?? undefined} />
                </td>
                <td>{fleet.city.name}</td>
                <td>
                  <Pill tone={fleet.status === "active" ? "good" : "bad"}>{fleet.status === "active" ? t("fleets.active") : t("fleets.suspended")}</Pill>
                </td>
                <td className="text-right tabular-nums">{fleet.drivers}</td>
                <td className="text-right tabular-nums">{fleet.online_drivers}</td>
                <td className="text-right tabular-nums">{fleet.members}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

    </>
  );
}

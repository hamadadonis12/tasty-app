import { DecisionForm } from "@/components/decision-form";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Card, Empty, Pill, Table, Who } from "@/components/ui";
import { ApiError, api, apiPage, shortDateTime } from "@/lib/api";
import { addFleetMember, assignFleetDriver, recordFleetHandIn, removeFleetMember, setFleetStatus, updateFleet } from "@/lib/fleet-actions";
import type { FleetCash, FleetDetail } from "@/lib/fleet-types";
import { getLocale, getT } from "@/lib/i18n/server";
import type { DriverRow } from "@/lib/types";

export const dynamic = "force-dynamic";

const box = "mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm";

function money(minor: number, currency: string): string {
  const units = Math.round(minor / 100)
    .toString()
    .replace(/\B(?=(\d{3})+(?!\d))/g, " ");
  return currency === "CDF" ? `${units} FC` : `${(minor / 100).toFixed(2)} ${currency}`;
}

/** One fleet partner: its details, logins, drivers and the cash it holds (docs/fleet/README.md). */
export default async function FleetPage({ params, searchParams }: { params: Promise<{ fleet: string }>; searchParams: Promise<{ q?: string }> }) {
  const { fleet: id } = await params;
  const { q = "" } = await searchParams;
  const t = await getT();
  const locale = await getLocale();
  let fleet: FleetDetail;
  let cash: FleetCash;

  try {
    [fleet, cash] = await Promise.all([api<FleetDetail>(`/admin/fleets/${encodeURIComponent(id)}`), api<FleetCash>(`/admin/fleets/${encodeURIComponent(id)}/cash`)]);
  } catch (error) {
    return <LoadFailure what={t("fleets.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const found = q.trim().length >= 2 ? (await apiPage<DriverRow>(`/admin/drivers?per_page=10&search=${encodeURIComponent(q.trim())}`).catch(() => ({ items: [] }))).items : [];

  return (
    <>
      <PageHeader
        title={fleet.name}
        description={t("fleets.detailIntro", { city: fleet.city.name ?? "" })}
        breadcrumbs={[{ label: t("fleets.title"), href: "/fleets" }]}
        badges={<Pill tone={fleet.status === "active" ? "good" : "bad"}>{fleet.status === "active" ? t("fleets.active") : t("fleets.suspended")}</Pill>}
      />

      {fleet.status === "suspended" && fleet.suspended_reason && (
        <p role="status" className="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-900">
          {t("fleets.suspendedBecause", { reason: fleet.suspended_reason })}
        </p>
      )}

      <Card title={t("fleets.driversTitle", { count: fleet.drivers })} description={t("fleets.driversIntro")}>
        {fleet.drivers_list.length === 0 ? (
          <Empty title={t("fleets.noDrivers")} />
        ) : (
          <Table
            caption={t("fleets.driversTitle", { count: fleet.drivers })}
            head={
              <tr>
                <th>{t("fleets.name")}</th>
                <th>{t("fleets.kyc")}</th>
                <th>{t("fleets.availability")}</th>
                <th />
              </tr>
            }
          >
            {fleet.drivers_list.map((d) => (
              <tr key={d.id}>
                <td className="py-2.5"><Who name={d.name ?? "—"} size={30} /></td>
                <td>
                  <Pill tone={d.kyc_status === "approved" ? "good" : "warn"}>{(["pending", "approved", "rejected", "suspended"] as const).includes(d.kyc_status as "pending") ? t(`kyc.${d.kyc_status as "pending"}`) : d.kyc_status}</Pill>
                </td>
                <td>
                  {d.paused ? <Pill tone="warn">{t("fleets.paused")}</Pill> : <Pill tone={d.availability === "online" ? "good" : "neutral"}>{d.availability === "online" ? t("src_page.online") : d.availability === "offline" ? t("src_page.offline") : d.availability}</Pill>}
                </td>
                <td className="text-right">
                  {!fleet.is_tastylife && (
                  <DecisionForm action={assignFleetDriver} label={t("fleets.moveBack")} confirm className="inline-flex items-end gap-2">
                    <input type="hidden" name="id" value={fleet.id} />
                    <input type="hidden" name="target" value="tastylife" />
                    <input type="hidden" name="driver_id" value={d.id} />
                    <input type="hidden" name="reason" value="Moved back to TastyLife from the console" />
                  </DecisionForm>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}

        {fleet.is_tastylife ? (
          <p className="mt-5 border-t border-line pt-4 text-sm text-ink-subtle">{t("fleets.tastylifeDrivers")}</p>
        ) : (
        <div className="mt-5 border-t border-line pt-4">
          <h3 className="text-sm font-medium">{t("fleets.addDriver")}</h3>
          <form className="mt-2 flex flex-wrap items-end gap-2" method="get">
            <label className="min-w-64 flex-1 text-sm">
              {t("fleets.findDriver")}
              <input name="q" defaultValue={q} className={box} placeholder={t("fleets.findDriverHint")} />
            </label>
            <button type="submit" className="rounded-xl border border-black/15 px-3 py-2 text-sm">
              {t("fleets.search")}
            </button>
          </form>
          {q.trim().length >= 2 && found.length === 0 && <p className="mt-2 text-sm text-black/60">{t("fleets.noMatch")}</p>}
          {found.length > 0 && (
            <ul className="mt-3 space-y-2">
              {found.map((d) => (
                <li key={d.id} className="flex flex-wrap items-end gap-3 rounded-xl border border-line p-3 text-sm">
                  <span className="min-w-48 flex-1">
                    <Who name={d.name} size={30} />
                    <span className="ml-2 text-xs text-black/60">
                      {(["pending", "approved", "rejected", "suspended"] as const).includes(d.kyc_status as "pending") ? t(`kyc.${d.kyc_status as "pending"}`) : d.kyc_status}
                    </span>
                  </span>
                  <DecisionForm action={assignFleetDriver} label={t("fleets.moveHere")} confirm className="flex flex-wrap items-end gap-2">
                    <input type="hidden" name="id" value={fleet.id} />
                    <input type="hidden" name="driver_id" value={d.id} />
                    <label className="text-xs">
                      {t("fleets.reason")}
                      <input name="reason" required minLength={3} className={box} />
                    </label>
                  </DecisionForm>
                </li>
              ))}
            </ul>
          )}
        </div>
        )}
      </Card>

      <div className="grid gap-4 lg:grid-cols-2 [&>*]:min-w-0">
        <Card title={t("fleets.details")}>
          <DecisionForm action={updateFleet} label={t("pricing.save")} className="grid gap-3 sm:grid-cols-2">
            <input type="hidden" name="id" value={fleet.id} />
            <label className="text-sm">
              {t("fleets.name")}
              <input name="name" required defaultValue={fleet.name} className={box} />
            </label>
            <label className="text-sm">
              {t("fleets.contactName")}
              <input name="contact_name" defaultValue={fleet.contact_name ?? ""} className={box} />
            </label>
            <label className="text-sm">
              {t("fleets.contactPhone")}
              <input name="contact_phone" type="tel" defaultValue={fleet.contact_phone ?? ""} className={box} />
            </label>
            <label className="text-sm">
              {t("fleets.contactEmail")}
              <input name="contact_email" type="email" defaultValue={fleet.contact_email ?? ""} className={box} />
            </label>
            <label className="flex items-center gap-2 text-sm sm:col-span-2">
              <input type="checkbox" name="require_shift" defaultChecked={fleet.require_shift} />
              {t("fleets.requireShift")}
            </label>
          </DecisionForm>
          <div className="mt-5 border-t border-line pt-4">
            <DecisionForm action={setFleetStatus} label={fleet.status === "active" ? t("fleets.suspend") : t("fleets.reactivate")} confirm danger={fleet.status === "active"} className="flex flex-wrap items-end gap-3">
              <input type="hidden" name="id" value={fleet.id} />
              <input type="hidden" name="to" value={fleet.status === "active" ? "suspend" : "reactivate"} />
              <label className="min-w-64 flex-1 text-sm">
                {t("fleets.reason")}
                <input name="reason" required minLength={3} className={box} />
              </label>
            </DecisionForm>
            <p className="mt-2 text-xs text-black/60">{t("fleets.suspendHelp")}</p>
          </div>
        </Card>

        <Card title={t("fleets.cash")} description={t("fleets.cashIntro")}>
          <p className="text-2xl font-semibold tabular-nums">
            {cash.held.length === 0 ? money(0, "CDF") : cash.held.map((h) => money(h.held_minor, h.currency)).join(" · ")}
          </p>
          <DecisionForm action={recordFleetHandIn} label={t("fleets.recordHandIn")} confirm className="mt-4 grid gap-3 sm:grid-cols-3">
            <input type="hidden" name="id" value={fleet.id} />
            <label className="text-sm">
              {t("fleets.amount")}
              <input name="amount" inputMode="decimal" required className={box} />
            </label>
            <label className="text-sm">
              {t("fleets.currency")}
              <select name="currency" className={box} defaultValue="CDF">
                <option value="CDF">CDF</option>
                <option value="USD">USD</option>
              </select>
            </label>
            <label className="text-sm">
              {t("fleets.note")}
              <input name="note" maxLength={255} className={box} />
            </label>
          </DecisionForm>
          {cash.recent.length > 0 && (
            <ul className="mt-4 space-y-1.5 border-t border-line pt-3 text-sm">
              {cash.recent.map((e, i) => (
                <li key={i} className="flex justify-between gap-3">
                  <span className="text-black/65">
                    {e.occurred_at ? shortDateTime(e.occurred_at, locale) : ""} · {e.kind === "received" ? t("fleets.received", { by: e.by ?? "" }) : t("fleets.handedIn", { by: e.by ?? "" })}
                  </span>
                  <span className="tabular-nums">{money(e.amount_minor, e.currency)}</span>
                </li>
              ))}
            </ul>
          )}
        </Card>
      </div>

      <Card title={t("fleets.logins")} description={t("fleets.loginsIntro")}>
        {fleet.members_list.length === 0 ? (
          <Empty title={t("fleets.noLogins")} />
        ) : (
          <Table
            caption={t("fleets.logins")}
            head={
              <tr>
                <th>{t("fleets.name")}</th>
                <th>{t("fleets.role")}</th>
                <th>{t("fleets.lastSignIn")}</th>
                <th />
              </tr>
            }
          >
            {fleet.members_list.map((m) => (
              <tr key={m.id}>
                <td className="py-2.5">
                  <div className="font-medium">{m.name}</div>
                  <div className="text-xs text-black/60">{m.email}</div>
                </td>
                <td>
                  <Pill tone={m.role === "owner" ? "info" : "neutral"}>{m.role === "owner" ? t("fleets.roleOwner") : t("fleets.roleDispatcher")}</Pill>
                </td>
                <td className="text-black/65">{m.last_login_at ? shortDateTime(m.last_login_at, locale) : t("fleets.never")}</td>
                <td className="text-right">
                  <DecisionForm action={removeFleetMember} label={t("fleets.remove")} confirm danger className="inline-flex">
                    <input type="hidden" name="id" value={fleet.id} />
                    <input type="hidden" name="member" value={String(m.id)} />
                  </DecisionForm>
                </td>
              </tr>
            ))}
          </Table>
        )}
        <DecisionForm action={addFleetMember} label={t("fleets.invite")} className="mt-4 grid gap-3 sm:grid-cols-3">
          <input type="hidden" name="id" value={fleet.id} />
          <label className="text-sm">
            {t("fleets.name")}
            <input name="name" required className={box} />
          </label>
          <label className="text-sm">
            {t("fleets.email")}
            <input name="email" type="email" required className={box} />
          </label>
          <label className="text-sm">
            {t("fleets.role")}
            <select name="role" className={box} defaultValue="dispatcher">
              <option value="dispatcher">{t("fleets.roleDispatcher")}</option>
              <option value="owner">{t("fleets.roleOwner")}</option>
            </select>
          </label>
        </DecisionForm>
      </Card>

    </>
  );
}

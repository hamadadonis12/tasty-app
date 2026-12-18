import { codeLabel } from "@/lib/labels";

import { KycDecision } from "@/components/kyc-decision";
import { DecisionForm } from "@/components/decision-form";
import { reviewDocument } from "@/lib/decision-actions";
import { Card, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { RevealPhone } from "@/components/reveal-phone";
import { ApiError, ago, api, shortDateTime } from "@/lib/api";
import type { Driver } from "@/lib/types";
import type { DriverCash } from "@/lib/operations-types";
import { DriverCashCard } from "@/components/driver-cash";
import { getLocale, getT } from "@/lib/i18n/server";
import { mayRevealPhone } from "@/lib/contact";
import { currentUser } from "@/lib/session";
import { PageHeader, SummaryCard } from "@/components/page";
import { Tabs } from "@/components/tabs";

export const dynamic = "force-dynamic";

export default async function DriverPage({ params }: { params: Promise<{ driver: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { driver: id } = await params;

  let driver: Driver;

  try {
    driver = await api<Driver>(`/admin/drivers/${id}`);
  } catch (error) {
    return (
      <LoadFailure
        what={t("src_drivers_driver_page.this_driver")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
      />
    );
  }

  const documents = driver.documents;
  // The number comes masked; "Show number" for those allowed (audited).
  const reveal = mayRevealPhone((await currentUser())?.permissions ?? null);

  // The cash the driver holds (review F4). Only administrators who manage
  // finance may see it; for anyone else the card is left out.
  let cash: DriverCash | null = null;
  try {
    cash = await api<DriverCash>(`/admin/drivers/${id}/cash`);
  } catch {
    cash = null;
  }

  return (
    <>
      <PageHeader
        title={driver.name}
        breadcrumbs={[{ label: t("src_layout.drivers"), href: "/drivers" }]}
        badges={
          <>
            <Pill tone={driver.kyc_status === "approved" ? "good" : "warn"}>{codeLabel(t, "kyc", driver.kyc_status)}</Pill>
            <Pill tone={driver.is_online ? "good" : "neutral"}>{driver.is_online ? t("src_page.online") : t("src_page.offline")}</Pill>
            {driver.suspended && <Pill tone="bad">{t("src_page.suspended")}</Pill>}
          </>
        }
        description={
          <>
        <div className="text-sm text-black/60">
          {driver.phone === null ? (
            t("src_drivers_driver_page.no_phone_on_file")
          ) : (
            <RevealPhone masked={driver.phone} target="driver" id={driver.id} allowed={reveal} />
          )}
        </div>
        {driver.contact_email && (
          // Given when applying and never verified (review L6): contact details, not a sign-in.
          <p className="text-sm text-black/60">
            {driver.contact_email} ({t("drivers.contact_email_unverified")})
          </p>
        )}
          </>
        }
      />

      <SummaryCard
        items={[
          { label: t("src_drivers_page.last_position"), value: driver.location?.recorded_at ? ago(driver.location.recorded_at, locale) : t("drivers.never") },
          { label: t("src_drivers_page.vehicle"), value: driver.vehicles.find((v) => v.active) ? codeLabel(t, "vehicle", driver.vehicles.find((v) => v.active)?.type) : null },
          { label: t("src_drivers_driver_page.managed_by"), value: driver.managed_by },
          { label: t("src_drivers_driver_page.kyc_decided"), value: driver.kyc_decided_at ? shortDateTime(driver.kyc_decided_at, locale) : null },
        ]}
      />

      <Tabs
        label={t("page.tabs")}
        items={[
          // A driver waiting for a decision opens on their papers (audit AP-02).
          ...(driver.kyc_status === "pending"
            ? [
          {
            id: "verification",
            label: t("kyc.documents"),
            count: documents?.length,
            content: (
              <>
                {/* The documents come first, so a decision is made after looking at them (audit AP-02). */}
                <Card title={t("kyc.documents")}>
                  {/*
                   * Left out by the API for an administrator who may not review
                   * identity papers; the page used to crash for them (NF-128).
                   */}
                  {documents === undefined ? (
                    <p className="text-sm text-black/60">{t("kyc.documentsHidden")}</p>
                  ) : documents.length === 0 ? (
                    <p className="text-sm text-black/60">{t("kyc.noDocuments")}</p>
                  ) : (
                    <ul className="space-y-2 text-sm">
                      {documents.map((doc) => (
                        <li key={doc.id} className="flex flex-wrap items-center justify-between gap-3">
                          <span>
                            {codeLabel(t, "documentType", doc.type)}{" "}
                            <span className="text-black/60">
                              · {codeLabel(t, "documentStatus", doc.status)}
                              {doc.reviewed_at ? ` · ${shortDateTime(doc.reviewed_at, locale)}` : ""}
                              {/* When it runs out (audit G-121). */}
                              {doc.expires_on ? ` · ${t("documents.expiresOn", { date: doc.expires_on })}` : ""}
                            </span>
                          </span>
                          {/* A renewal sent by a driver who is already working (G-121). */}
                          {doc.status === "pending" && driver.kyc_status === "approved" && (
                            <div className="flex w-full flex-wrap gap-3">
                              <DecisionForm action={reviewDocument} label={t("documents.approve")} confirm className="flex flex-wrap items-end gap-2">
                                <input type="hidden" name="driver" value={driver.id} />
                                <input type="hidden" name="document" value={doc.id} />
                                <input type="hidden" name="decision" value="approved" />
                                <label className="text-xs">
                                  {t("documents.expires")}
                                  <input
                                    type="date"
                                    name="expires_on"
                                    defaultValue={doc.expires_on ?? ""}
                                    className="mt-1 block rounded-xl border border-black/15 bg-surface px-2 py-1 text-sm"
                                  />
                                </label>
                              </DecisionForm>
                              <DecisionForm action={reviewDocument} label={t("documents.reject")} confirm danger className="flex flex-wrap items-end gap-2">
                                <input type="hidden" name="driver" value={driver.id} />
                                <input type="hidden" name="document" value={doc.id} />
                                <input type="hidden" name="decision" value="rejected" />
                                <input name="note" required placeholder={t("documents.rejectReason")} className="rounded-xl border border-black/15 bg-surface px-2 py-1 text-sm" />
                              </DecisionForm>
                            </div>
                          )}
                          <a
                            href={`/documents/${driver.id}/${doc.id}`}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="rounded-lg border border-black/20 px-3 py-1 font-medium underline"
                          >
                            {t("kyc.open")}
                          </a>
                          {/* Accepting needs it opened first (staging report, S7). */}
                          {doc.status === "pending" && !doc.opened_at && (
                            <span className="basis-full text-xs font-medium text-amber-800">{t("documents.notOpened")}</span>
                          )}
                        </li>
                      ))}
                    </ul>
                  )}
                </Card>

                <KycDecision driverId={driver.id} current={driver.kyc_status} hasDocuments={(documents?.length ?? 0) > 0} />

                <Card title={t("src_drivers_driver_page.verification_history")}>
                  {driver.kyc_history.length === 0 ? (
                    <p className="text-sm text-black/60">
                      {t("src_drivers_driver_page.no_recorded_decisions_the_seeded_approva")}
                    </p>
                  ) : (
                    <Table
                      head={
                        <tr>
                          <th className="py-2 pr-3">{t("src_audit_page.when")}</th>
                          <th className="py-2 pr-3">{t("kyc.previously")}</th>
                          <th className="py-2 pr-3">{t("src_c_kyc_decision.decision")}</th>
                          <th className="py-2 pr-3">{t("src_c_delivery_controls.reason")}</th>
                        </tr>
                      }
                    >
                      {/* The API sends from/to/occurred_at; who decided is in the audit log (NF-128). */}
                      {driver.kyc_history.map((entry, index) => (
                        <tr key={`${entry.occurred_at}-${index}`}>
                          <td className="py-2 pr-3 whitespace-nowrap text-black/60">
                            {shortDateTime(entry.occurred_at, locale)}
                          </td>
                          <td className="py-2 pr-3 text-black/60">{codeLabel(t, "kyc", entry.from)}</td>
                          <td className="py-2 pr-3 font-medium">{codeLabel(t, "kyc", entry.to)}</td>
                          <td className="py-2 pr-3 text-black/70">{entry.reason ?? "—"}</td>
                        </tr>
                      ))}
                    </Table>
                  )}
                </Card>
              </>
            ),
          },
          {
            id: "profile",
            label: t("drivers.profileTab"),
            content: (
              <>
                <div className="grid gap-4 md:grid-cols-2 [&>*]:min-w-0">
                  <Card title={t("src_c_restaurant_status.status")}>
                    <dl className="space-y-2 text-sm">
                      <Row label={t("src_drivers_page.availability")} value={driver.is_online ? t("src_page.online") : t("src_page.offline")} />
                      <Row label={t("src_page.suspended")} value={driver.suspended ? t("src_restaurants_page.yes") : t("src_restaurants_page.no")} />
                      <Row label={t("src_drivers_driver_page.managed_by")} value={driver.managed_by ?? "—"} />
                      <Row label={t("src_drivers_driver_page.kyc_decided")} value={shortDateTime(driver.kyc_decided_at, locale)} />
                      {driver.kyc_reason && <Row label={t("src_drivers_driver_page.reason_on_file")} value={driver.kyc_reason} />}
                      <Row
                        label={t("src_drivers_page.last_position")}
                        value={driver.location?.recorded_at ? ago(driver.location.recorded_at, locale) : "never"}
                      />
                      <Row label={t("src_drivers_driver_page.dispatch_cell")} value={driver.location?.h3_cell ?? "—"} />
                    </dl>

                    {driver.location && !driver.location.is_fresh && (
                      <p className="mt-3 text-sm text-amber-900">
                        {driver.is_online
                          ? t("src_drivers_driver_page.this_driver_shows_as_online_but_their_la")
                          : t("src_drivers_driver_page.this_driver_s_last_position_is_older_tha")}
                      </p>
                    )}
                  </Card>

                  <Card title={t("src_drivers_driver_page.vehicles")}>
                    {driver.vehicles.length === 0 ? (
                      <p className="text-sm text-black/60">{t("src_drivers_driver_page.none_recorded")}</p>
                    ) : (
                      <ul className="space-y-2 text-sm">
                        {driver.vehicles.map((vehicle) => (
                          <li key={vehicle.id} className="flex items-center justify-between gap-3">
                            <span>
                              {codeLabel(t, "vehicle", vehicle.type)}
                              {vehicle.plate && <span className="text-black/65"> · {vehicle.plate}</span>}
                            </span>
                            {vehicle.active && <Pill tone="good">{t("src_drivers_driver_page.in_use")}</Pill>}
                          </li>
                        ))}
                      </ul>
                    )}
                  </Card>
                </div>

                {/* The terms they accepted and where they are paid (tracker G-121).
                    Left out when an older API does not send them yet. */}
                {driver.agreement && driver.payout_account && (
                <Card title={t("terms.driverCard")}>
                  <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1 text-sm">
                    <dt className="text-black/60">{t("terms.accepted")}</dt>
                    <dd>
                      {driver.agreement.accepted_version
                        ? t("terms.acceptedVersion", {
                            version: driver.agreement.accepted_version,
                            date: driver.agreement.accepted_at ? shortDateTime(driver.agreement.accepted_at, locale) : "—",
                          })
                        : t("terms.neverAccepted")}
                      {driver.agreement.must_accept && (
                        <>
                          {" "}
                          <Pill tone="warn">{t("terms.mustAccept", { version: driver.agreement.version_in_force ?? "—" })}</Pill>
                        </>
                      )}
                      {driver.agreement.accepted_ip && (
                        <span className="block text-xs text-black/60">
                          {driver.agreement.accepted_ip}
                          {driver.agreement.accepted_device ? ` · ${driver.agreement.accepted_device}` : ""}
                        </span>
                      )}
                    </dd>
                    <dt className="text-black/60">{t("payout.paidTo")}</dt>
                    <dd>
                      {driver.payout_account.in_use ?? t("payout.noneInUse")}
                      {driver.payout_account.waiting && (
                        <span className="block text-xs text-black/60">{t("payout.waitingChange", { label: driver.payout_account.waiting })}</span>
                      )}
                    </dd>
                  </dl>
                </Card>
                )}

                <Card title={t("drivers.phones")}>
                  {(driver.devices ?? []).length === 0 ? (
                    <p className="text-sm text-black/60">{t("drivers.phones_none")}</p>
                  ) : (
                    <ul className="space-y-2 text-sm">
                      {(driver.devices ?? []).map((device, index) => (
                        <li key={`${device.platform}-${device.model ?? ""}-${index}`} className="flex flex-wrap items-center justify-between gap-3">
                          <span>
                            {t(`drivers.platform.${device.platform}`)}
                            {device.model && <span className="text-black/65"> · {device.model}</span>}
                            {device.os_version && <span className="text-black/65"> · {device.os_version}</span>}
                            {device.app_version && <span className="text-black/65"> · v{device.app_version}</span>}
                            {device.last_seen_at && (
                              <span className="text-black/60">
                                {" "}
                                · {t("drivers.phone_last_seen")} {ago(device.last_seen_at, locale)}
                              </span>
                            )}
                          </span>
                          <span className="flex gap-2">
                            {device.signed_up_on && <Pill tone="neutral">{t("drivers.phone_signed_up_on")}</Pill>}
                            <Pill tone={device.push ? "good" : "warn"}>
                              {device.push ? t("drivers.phone_push_on") : t("drivers.phone_push_off")}
                            </Pill>
                          </span>
                        </li>
                      ))}
                    </ul>
                  )}
                </Card>
              </>
            ),
          },
              ]
            : [
          {
            id: "profile",
            label: t("drivers.profileTab"),
            content: (
              <>
                <div className="grid gap-4 md:grid-cols-2 [&>*]:min-w-0">
                  <Card title={t("src_c_restaurant_status.status")}>
                    <dl className="space-y-2 text-sm">
                      <Row label={t("src_drivers_page.availability")} value={driver.is_online ? t("src_page.online") : t("src_page.offline")} />
                      <Row label={t("src_page.suspended")} value={driver.suspended ? t("src_restaurants_page.yes") : t("src_restaurants_page.no")} />
                      <Row label={t("src_drivers_driver_page.managed_by")} value={driver.managed_by ?? "—"} />
                      <Row label={t("src_drivers_driver_page.kyc_decided")} value={shortDateTime(driver.kyc_decided_at, locale)} />
                      {driver.kyc_reason && <Row label={t("src_drivers_driver_page.reason_on_file")} value={driver.kyc_reason} />}
                      <Row
                        label={t("src_drivers_page.last_position")}
                        value={driver.location?.recorded_at ? ago(driver.location.recorded_at, locale) : "never"}
                      />
                      <Row label={t("src_drivers_driver_page.dispatch_cell")} value={driver.location?.h3_cell ?? "—"} />
                    </dl>

                    {driver.location && !driver.location.is_fresh && (
                      <p className="mt-3 text-sm text-amber-900">
                        {driver.is_online
                          ? t("src_drivers_driver_page.this_driver_shows_as_online_but_their_la")
                          : t("src_drivers_driver_page.this_driver_s_last_position_is_older_tha")}
                      </p>
                    )}
                  </Card>

                  <Card title={t("src_drivers_driver_page.vehicles")}>
                    {driver.vehicles.length === 0 ? (
                      <p className="text-sm text-black/60">{t("src_drivers_driver_page.none_recorded")}</p>
                    ) : (
                      <ul className="space-y-2 text-sm">
                        {driver.vehicles.map((vehicle) => (
                          <li key={vehicle.id} className="flex items-center justify-between gap-3">
                            <span>
                              {codeLabel(t, "vehicle", vehicle.type)}
                              {vehicle.plate && <span className="text-black/65"> · {vehicle.plate}</span>}
                            </span>
                            {vehicle.active && <Pill tone="good">{t("src_drivers_driver_page.in_use")}</Pill>}
                          </li>
                        ))}
                      </ul>
                    )}
                  </Card>
                </div>

                {/* The terms they accepted and where they are paid (tracker G-121).
                    Left out when an older API does not send them yet. */}
                {driver.agreement && driver.payout_account && (
                <Card title={t("terms.driverCard")}>
                  <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1 text-sm">
                    <dt className="text-black/60">{t("terms.accepted")}</dt>
                    <dd>
                      {driver.agreement.accepted_version
                        ? t("terms.acceptedVersion", {
                            version: driver.agreement.accepted_version,
                            date: driver.agreement.accepted_at ? shortDateTime(driver.agreement.accepted_at, locale) : "—",
                          })
                        : t("terms.neverAccepted")}
                      {driver.agreement.must_accept && (
                        <>
                          {" "}
                          <Pill tone="warn">{t("terms.mustAccept", { version: driver.agreement.version_in_force ?? "—" })}</Pill>
                        </>
                      )}
                      {driver.agreement.accepted_ip && (
                        <span className="block text-xs text-black/60">
                          {driver.agreement.accepted_ip}
                          {driver.agreement.accepted_device ? ` · ${driver.agreement.accepted_device}` : ""}
                        </span>
                      )}
                    </dd>
                    <dt className="text-black/60">{t("payout.paidTo")}</dt>
                    <dd>
                      {driver.payout_account.in_use ?? t("payout.noneInUse")}
                      {driver.payout_account.waiting && (
                        <span className="block text-xs text-black/60">{t("payout.waitingChange", { label: driver.payout_account.waiting })}</span>
                      )}
                    </dd>
                  </dl>
                </Card>
                )}

                <Card title={t("drivers.phones")}>
                  {(driver.devices ?? []).length === 0 ? (
                    <p className="text-sm text-black/60">{t("drivers.phones_none")}</p>
                  ) : (
                    <ul className="space-y-2 text-sm">
                      {(driver.devices ?? []).map((device, index) => (
                        <li key={`${device.platform}-${device.model ?? ""}-${index}`} className="flex flex-wrap items-center justify-between gap-3">
                          <span>
                            {t(`drivers.platform.${device.platform}`)}
                            {device.model && <span className="text-black/65"> · {device.model}</span>}
                            {device.os_version && <span className="text-black/65"> · {device.os_version}</span>}
                            {device.app_version && <span className="text-black/65"> · v{device.app_version}</span>}
                            {device.last_seen_at && (
                              <span className="text-black/60">
                                {" "}
                                · {t("drivers.phone_last_seen")} {ago(device.last_seen_at, locale)}
                              </span>
                            )}
                          </span>
                          <span className="flex gap-2">
                            {device.signed_up_on && <Pill tone="neutral">{t("drivers.phone_signed_up_on")}</Pill>}
                            <Pill tone={device.push ? "good" : "warn"}>
                              {device.push ? t("drivers.phone_push_on") : t("drivers.phone_push_off")}
                            </Pill>
                          </span>
                        </li>
                      ))}
                    </ul>
                  )}
                </Card>
              </>
            ),
          },
          {
            id: "verification",
            label: t("kyc.documents"),
            count: documents?.length,
            content: (
              <>
                {/* The documents come first, so a decision is made after looking at them (audit AP-02). */}
                <Card title={t("kyc.documents")}>
                  {/*
                   * Left out by the API for an administrator who may not review
                   * identity papers; the page used to crash for them (NF-128).
                   */}
                  {documents === undefined ? (
                    <p className="text-sm text-black/60">{t("kyc.documentsHidden")}</p>
                  ) : documents.length === 0 ? (
                    <p className="text-sm text-black/60">{t("kyc.noDocuments")}</p>
                  ) : (
                    <ul className="space-y-2 text-sm">
                      {documents.map((doc) => (
                        <li key={doc.id} className="flex flex-wrap items-center justify-between gap-3">
                          <span>
                            {codeLabel(t, "documentType", doc.type)}{" "}
                            <span className="text-black/60">
                              · {codeLabel(t, "documentStatus", doc.status)}
                              {doc.reviewed_at ? ` · ${shortDateTime(doc.reviewed_at, locale)}` : ""}
                              {/* When it runs out (audit G-121). */}
                              {doc.expires_on ? ` · ${t("documents.expiresOn", { date: doc.expires_on })}` : ""}
                            </span>
                          </span>
                          {/* A renewal sent by a driver who is already working (G-121). */}
                          {doc.status === "pending" && driver.kyc_status === "approved" && (
                            <div className="flex w-full flex-wrap gap-3">
                              <DecisionForm action={reviewDocument} label={t("documents.approve")} confirm className="flex flex-wrap items-end gap-2">
                                <input type="hidden" name="driver" value={driver.id} />
                                <input type="hidden" name="document" value={doc.id} />
                                <input type="hidden" name="decision" value="approved" />
                                <label className="text-xs">
                                  {t("documents.expires")}
                                  <input
                                    type="date"
                                    name="expires_on"
                                    defaultValue={doc.expires_on ?? ""}
                                    className="mt-1 block rounded-xl border border-black/15 bg-surface px-2 py-1 text-sm"
                                  />
                                </label>
                              </DecisionForm>
                              <DecisionForm action={reviewDocument} label={t("documents.reject")} confirm danger className="flex flex-wrap items-end gap-2">
                                <input type="hidden" name="driver" value={driver.id} />
                                <input type="hidden" name="document" value={doc.id} />
                                <input type="hidden" name="decision" value="rejected" />
                                <input name="note" required placeholder={t("documents.rejectReason")} className="rounded-xl border border-black/15 bg-surface px-2 py-1 text-sm" />
                              </DecisionForm>
                            </div>
                          )}
                          <a
                            href={`/documents/${driver.id}/${doc.id}`}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="rounded-lg border border-black/20 px-3 py-1 font-medium underline"
                          >
                            {t("kyc.open")}
                          </a>
                          {/* Accepting needs it opened first (staging report, S7). */}
                          {doc.status === "pending" && !doc.opened_at && (
                            <span className="basis-full text-xs font-medium text-amber-800">{t("documents.notOpened")}</span>
                          )}
                        </li>
                      ))}
                    </ul>
                  )}
                </Card>

                <KycDecision driverId={driver.id} current={driver.kyc_status} hasDocuments={(documents?.length ?? 0) > 0} />

                <Card title={t("src_drivers_driver_page.verification_history")}>
                  {driver.kyc_history.length === 0 ? (
                    <p className="text-sm text-black/60">
                      {t("src_drivers_driver_page.no_recorded_decisions_the_seeded_approva")}
                    </p>
                  ) : (
                    <Table
                      head={
                        <tr>
                          <th className="py-2 pr-3">{t("src_audit_page.when")}</th>
                          <th className="py-2 pr-3">{t("kyc.previously")}</th>
                          <th className="py-2 pr-3">{t("src_c_kyc_decision.decision")}</th>
                          <th className="py-2 pr-3">{t("src_c_delivery_controls.reason")}</th>
                        </tr>
                      }
                    >
                      {/* The API sends from/to/occurred_at; who decided is in the audit log (NF-128). */}
                      {driver.kyc_history.map((entry, index) => (
                        <tr key={`${entry.occurred_at}-${index}`}>
                          <td className="py-2 pr-3 whitespace-nowrap text-black/60">
                            {shortDateTime(entry.occurred_at, locale)}
                          </td>
                          <td className="py-2 pr-3 text-black/60">{codeLabel(t, "kyc", entry.from)}</td>
                          <td className="py-2 pr-3 font-medium">{codeLabel(t, "kyc", entry.to)}</td>
                          <td className="py-2 pr-3 text-black/70">{entry.reason ?? "—"}</td>
                        </tr>
                      ))}
                    </Table>
                  )}
                </Card>
              </>
            ),
          },
              ]),
          ...(cash
            ? [
              {
                id: "money",
                label: t("drivers.moneyTab"),
                content: (
                  <>
                    {cash && <DriverCashCard cash={cash} t={t} locale={locale} />}
                  </>
                ),
              },
              ]
            : []),
        ]}
      />
    </>
  );
}

function Row({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex justify-between gap-4">
      <dt className="text-black/65">{label}</dt>
      <dd className="text-right font-medium">{value}</dd>
    </div>
  );
}

import { ActionForm } from "@/components/action-form";
import { Card, Empty, ErrorPanel, Pill, PageHeader } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import { shortDate, shortDateTime } from "@/lib/format";
import type { MessageKey } from "@/lib/i18n/messages";
import { getLocale, getT } from "@/lib/i18n/server";
import { ownedRestaurants } from "@/lib/session";

import { acceptContract, uploadDocument } from "./actions";
import { PayoutForm } from "./payout-form";
import { percent, type Compliance, type DocumentSlot } from "./types";
import { DateField } from "@/components/date-time-fields";

export const dynamic = "force-dynamic";

const input = "mt-1 min-h-11 w-full rounded-xl border border-black/15 bg-white px-3 text-sm";

const STATE_TONE = { approved: "good", pending: "info", rejected: "bad", expired: "bad", missing: "warn" } as const;

/**
 * Compliance (close-out A5): the restaurant's papers, the contract to accept
 * and where it is paid. TastyLife switches a restaurant on only when all
 * three are done; the API checks it, this page helps the owner get there.
 * Owners only: the API refuses staff.
 */
export default async function CompliancePage() {
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();

  if (restaurants.length === 0) {
    return <Empty title={t("compliance.title")} detail={t("dashboard.noBranchesDetail")} />;
  }

  const results: (Compliance | { failed: string; name: string })[] = await Promise.all(
    restaurants.map(async (restaurant) => {
      try {
        return await api<Compliance>(`/owner/restaurants/${restaurant.id}/compliance`);
      } catch (error) {
        return { failed: error instanceof ApiError ? error.message : t("common.unknownError"), name: restaurant.name };
      }
    }),
  );

  return (
    <>
      <PageHeader title={t("compliance.title")} detail={t("compliance.intro")} />

      {results.map((c) => {
        if ("failed" in c) {
          return <ErrorPanel key={c.name} title={t("compliance.loadFailed", { restaurant: c.name })} detail={c.failed} />;
        }

        const contract = c.contract.in_force;
        const payout = c.payout_account;

        return (
          <div key={c.restaurant.id} className="space-y-4">
            <Card title={c.restaurant.name}>
              {c.ready ? (
                <Pill tone="good">{t("compliance.ready")}</Pill>
              ) : (
                <div className="space-y-2 text-sm">
                  <Pill tone="warn">{t("compliance.notReady")}</Pill>
                  <ul className="list-disc pl-5">
                    {c.missing.map((m) => (
                      <li key={m}>{t(`compliance.missing.${m}` as MessageKey)}</li>
                    ))}
                  </ul>
                </div>
              )}
            </Card>

            {c.documents.some((slot) => slot.state !== "approved" && (slot.required || slot.state !== "missing")) && (
              <p role="status" className="flex flex-wrap items-center gap-2 rounded-[1.125rem] border border-warning/30 bg-warning-soft px-5 py-3.5 text-sm text-ink">
                <span aria-hidden="true" className="inline-flex h-5 w-5 items-center justify-center rounded-full border border-warning text-xs font-bold text-warning">!</span>
                <b className="font-semibold text-warning">{t("compliance.needsAttention")}</b>
                {c.documents
                  .filter((slot) => slot.state !== "approved" && (slot.required || slot.state !== "missing"))
                  .map((slot) => t(`compliance.type.${slot.type}` as MessageKey))
                  .join(", ")}
              </p>
            )}

            <section aria-labelledby={`docs-${c.restaurant.id}`} className="overflow-hidden rounded-panel border bg-surface">
              <div className="px-5 pb-3 pt-5">
                <h2 id={`docs-${c.restaurant.id}`} className="text-[1.0625rem] font-semibold text-ink">
                  {t("compliance.documents")}
                </h2>
                <p className="mt-0.5 text-sm text-ink-muted">{t("compliance.documentsHelp")}</p>
              </div>
              <div className="hidden grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1fr)_auto] gap-4 border-y border-line bg-muted px-5 py-2.5 text-xs font-medium text-ink-muted md:grid">
                <span>{t("compliance.colPaper")}</span>
                <span>{t("compliance.colValid")}</span>
                <span>{t("compliance.colChecked")}</span>
                <span className="w-24" />
              </div>
              <ul className="divide-y divide-line">
                {c.documents.map((slot) => (
                  <DocumentRow key={slot.type} slot={slot} restaurant={c.restaurant.id} t={t} locale={locale} />
                ))}
              </ul>
            </section>

            <div className="grid items-start gap-5 xl:grid-cols-2 [&>*]:min-w-0">

            <Card title={t("compliance.contract")}>
              {contract === null ? (
                <p className="text-sm text-black/65">{t("compliance.noContract")}</p>
              ) : (
                <div className="space-y-3 text-sm">
                  <p className="font-semibold">
                    {contract.title} · {t("compliance.version", { version: contract.version })}
                  </p>
                  <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1">
                    <dt className="text-black/65">{t("compliance.commission")}</dt>
                    <dd>{percent(contract.commission_bps)}</dd>
                    <dt className="text-black/65">{t("compliance.payoutTerms")}</dt>
                    <dd className="whitespace-pre-line">{contract.payout_terms}</dd>
                  </dl>
                  <div className="max-h-80 overflow-y-auto whitespace-pre-line rounded-xl border border-line bg-muted p-3">
                    {contract.body}
                  </div>
                  {c.contract.must_accept ? (
                    <ActionForm action={acceptContract} submitLabel={t("compliance.accept")} className="space-y-2">
                      <input type="hidden" name="restaurant" value={c.restaurant.id} />
                      <input type="hidden" name="version" value={contract.version} />
                      {c.contract.last_accepted_version && (
                        <p className="text-amber-900">{t("compliance.newVersion", { version: c.contract.last_accepted_version })}</p>
                      )}
                      <label className="flex min-h-11 items-center gap-2">
                        <input type="checkbox" name="read" required /> {t("compliance.readAndAgree")}
                      </label>
                    </ActionForm>
                  ) : (
                    <Pill tone="good">{t("compliance.acceptedOn", { date: shortDateTime(c.contract.accepted_at, locale) })}</Pill>
                  )}
                </div>
              )}
            </Card>

            <Card title={t("compliance.payout")}>
              <div className="space-y-2 text-sm">
                <p>
                  <span className="text-black/65">{t("compliance.payoutInUse")} </span>
                  {payout.in_use?.label ?? t("compliance.none")}
                </p>
                {payout.waiting && (
                  <p>
                    <span className="text-black/65">{t("compliance.payoutWaiting")} </span>
                    {payout.waiting.label}{" "}
                    <Pill tone="info">
                      {payout.waiting.state === "pending"
                        ? t("compliance.payoutChecking")
                        : t("compliance.payoutFrom", { date: shortDateTime(payout.waiting.usable_from, locale) })}
                    </Pill>
                  </p>
                )}
                {payout.rejected && (
                  <p className="text-red-800">
                    {t("compliance.payoutRefused", { label: payout.rejected.label, reason: payout.rejected.rejection_reason ?? "" })}
                  </p>
                )}
                <p className="text-black/65">{t("compliance.payoutHelp", { hours: String(payout.hold_hours) })}</p>
              </div>
              <div className="mt-4">
                <PayoutForm restaurant={c.restaurant.id} networks={payout.networks} />
              </div>
            </Card>
            </div>
          </div>
        );
      })}
    </>
  );
}

function DocumentRow({
  slot,
  restaurant,
  t,
  locale,
}: {
  slot: DocumentSlot;
  restaurant: string;
  t: Awaited<ReturnType<typeof getT>>;
  locale: Awaited<ReturnType<typeof getLocale>>;
}) {
  const approved = slot.approved;

  return (
    <li className="px-5 py-3.5 text-sm">
      <details className="group">
        <summary className="grid cursor-pointer list-none grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 md:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1fr)_auto]">
          <span className="min-w-0">
            <span className="block font-semibold text-ink">{t(`compliance.type.${slot.type}` as MessageKey)}</span>
            {!slot.required && <span className="text-xs text-ink-subtle">{t("compliance.optional")}</span>}
          </span>
          <span className="order-3 text-ink-muted md:order-none">
            {approved?.expires_on ? shortDate(approved.expires_on, locale) : approved ? t("compliance.noEnd") : "—"}
          </span>
          <span className="order-4 md:order-none">
            <Pill tone={STATE_TONE[slot.state]}>{t(`compliance.state.${slot.state}` as MessageKey)}</Pill>
          </span>
          <span className="inline-flex min-h-9 w-24 items-center justify-center rounded-control border border-line-strong bg-surface text-sm font-semibold text-ink group-open:bg-ink group-open:text-surface">
            {t(approved || slot.pending ? "compliance.replace" : "compliance.send")}
          </span>
        </summary>
        {slot.pending && <p className="mt-2 text-ink-muted">{t("compliance.waitingSince", { date: shortDateTime(slot.pending.uploaded_at, locale) })}</p>}
        {slot.rejected && <p className="mt-2 text-danger">{t("compliance.refusedBecause", { reason: slot.rejected.review_note ?? "" })}</p>}
        <div className="mt-3 rounded-xl bg-muted p-3">
      <ActionForm action={uploadDocument} submitLabel={t(approved || slot.pending ? "compliance.replace" : "compliance.send")} quiet className="mt-2 flex flex-wrap items-end gap-2">
        <input type="hidden" name="restaurant" value={restaurant} />
        <input type="hidden" name="type" value={slot.type} />
        <label className="block">
          <span className="sr-only">{t("compliance.file")}</span>
          <input type="file" name="file" required accept="image/jpeg,image/png,application/pdf" className="min-h-11 text-sm" />
        </label>
        {slot.type !== "owner_id" && slot.type !== "health_permit" ? (
          <label className="block">
            <span className="text-black/65">{t("compliance.reference")}</span>
            <input name="reference" maxLength={80} className={input} />
          </label>
        ) : (
          <label className="block">
            <span className="text-black/65">{t("compliance.expiresField")}</span>
            <DateField  name="expires_on" className={input} />
          </label>
        )}
      </ActionForm>
        </div>
      </details>
    </li>
  );
}

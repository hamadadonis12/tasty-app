import { ActionForm } from "@/components/action-form";
import { Card, Empty, ErrorPanel, Pill } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import { shortDate, shortDateTime } from "@/lib/format";
import type { MessageKey } from "@/lib/i18n/messages";
import { getLocale, getT } from "@/lib/i18n/server";
import { ownedRestaurants } from "@/lib/session";

import { acceptContract, uploadDocument } from "./actions";
import { PayoutForm } from "./payout-form";
import { percent, type Compliance, type DocumentSlot } from "./types";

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
      <h1 className="text-xl font-semibold">{t("compliance.title")}</h1>
      <p className="text-sm text-black/65">{t("compliance.intro")}</p>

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

            <Card title={t("compliance.documents")}>
              <p className="mb-3 text-sm text-black/65">{t("compliance.documentsHelp")}</p>
              <ul className="space-y-4">
                {c.documents.map((slot) => (
                  <DocumentRow key={slot.type} slot={slot} restaurant={c.restaurant.id} t={t} locale={locale} />
                ))}
              </ul>
            </Card>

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
                  <div className="max-h-80 overflow-y-auto whitespace-pre-line rounded-xl border border-black/10 bg-black/[0.02] p-3">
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
    <li className="rounded-xl border border-black/10 p-3 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <span className="font-semibold">{t(`compliance.type.${slot.type}` as MessageKey)}</span>
        {!slot.required && <span className="text-black/65">({t("compliance.optional")})</span>}
        <Pill tone={STATE_TONE[slot.state]}>{t(`compliance.state.${slot.state}` as MessageKey)}</Pill>
      </div>
      {approved?.expires_on && (
        <p className="mt-1 text-black/65">{t("compliance.expiresOn", { date: shortDate(approved.expires_on, locale) })}</p>
      )}
      {slot.pending && <p className="mt-1 text-black/65">{t("compliance.waitingSince", { date: shortDateTime(slot.pending.uploaded_at, locale) })}</p>}
      {slot.rejected && (
        <p className="mt-1 text-red-800">{t("compliance.refusedBecause", { reason: slot.rejected.review_note ?? "" })}</p>
      )}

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
            <input type="date" name="expires_on" className={input} />
          </label>
        )}
      </ActionForm>
    </li>
  );
}

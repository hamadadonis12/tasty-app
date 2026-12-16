import { ActionForm, Choice, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader, ViewTabs } from "@/components/page";
import { PlusTabs } from "@/components/plus-tabs";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { ApiError, api, apiPage, shortDateTime } from "@/lib/api";
import type { MessageKey } from "@/lib/i18n/messages";
import { getLocale, getT } from "@/lib/i18n/server";
import { cancelPlus, extendPlus, grantPlus } from "@/lib/plus-actions";
import type { PlusMember, PlusPlan } from "@/lib/plus-types";

export const dynamic = "force-dynamic";

const VIEWS = ["live", "pending", "ended", "all"] as const;
type View = (typeof VIEWS)[number];

/**
 * TastyLife Plus members (docs/ops/tastylife-plus.md): who has it, until
 * when and how (paid, trial, gift); give a trial or a gift, extend, cancel.
 * Every change is in the audit trail.
 */
export default async function PlusMembersPage({ searchParams }: { searchParams?: Promise<{ status?: string; customer?: string }> } = {}) {
  const t = await getT();
  const locale = await getLocale();
  const params = (await searchParams) ?? {};
  const view: View = VIEWS.includes(params.status as View) ? (params.status as View) : "live";
  const forCustomer = /^[0-9a-f-]{36}$/i.test(params.customer ?? "") ? (params.customer as string) : "";

  let members: PlusMember[];
  let plans: PlusPlan[];
  let counts: { live?: number; pending?: number } = {};
  try {
    const query = `status=${view}${forCustomer ? `&customer_id=${forCustomer}` : ""}`;
    const [page, allPlans] = await Promise.all([apiPage<PlusMember>(`/admin/plus/subscribers?${query}`), api<PlusPlan[]>("/admin/plus/plans")]);
    members = page.items;
    counts = (page.meta.counts as typeof counts | undefined) ?? {};
    plans = allPlans;
  } catch (error) {
    return <LoadFailure what={t("plus.members")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader title={t("plus.title")} description={t("plus.membersIntro")} />
      <PlusTabs t={t} current="members" />

      <Card title={t("plus.give")} description={t("plus.giveNote")}>
        {plans.length === 0 ? (
          <Empty title={t("plus.noPlans")} detail={t("plus.noPlansDetail")} />
        ) : (
          <ActionForm action={grantPlus} submitLabel={t("plus.giveButton")} className="grid gap-2 text-sm md:grid-cols-3">
            <Field label={t("plus.customer")} name="customer" required defaultValue={forCustomer} placeholder="+243 81 234 5678" />
            <Choice label={t("plus.plan")} name="plan_id" options={plans.map((p) => ({ value: p.id, label: p.name_en }))} />
            <Choice label={t("plus.kind")} name="source" options={[{ value: "trial", label: t("plus.source.trial") }, { value: "gift", label: t("plus.source.gift") }]} />
            <Field label={t("plus.endsAt")} name="ends_at" type="datetime-local" required />
            <Field label={t("plus.note")} name="note" className="md:col-span-2" />
          </ActionForm>
        )}
      </Card>

      <ViewTabs
        label={t("page.filters")}
        items={VIEWS.map((v) => ({
          href: `/plus/members?status=${v}`,
          label: t(`plus.view.${v}` as MessageKey),
          current: view === v,
          ...(v === "live" && counts.live !== undefined ? { count: counts.live } : {}),
          ...(v === "pending" && counts.pending !== undefined ? { count: counts.pending } : {}),
        }))}
      />

      <Card>
        {members.length === 0 ? (
          <Empty title={t("plus.noMembers")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("plus.customer")}</th>
                <th className="py-2 pr-3">{t("plus.plan")}</th>
                <th className="py-2 pr-3">{t("plus.statusCol")}</th>
                <th className="py-2 pr-3">{t("plus.until")}</th>
                <th className="py-2 pr-3" />
              </tr>
            }
          >
            {members.map((m) => (
              <tr key={m.id} className="align-top">
                <td className="py-2 pr-3">
                  {m.customer ? (
                    <a className="underline" href={`/customers/${m.customer.id}`}>
                      {m.customer.name ?? m.customer.id}
                    </a>
                  ) : (
                    "—"
                  )}
                  {m.note && <span className="block text-xs text-black/60">{m.note}</span>}
                </td>
                <td className="py-2 pr-3">
                  {m.plan?.name ?? "—"}
                  <span className="block text-xs text-black/60">{t(`plus.source.${m.source}` as MessageKey)}</span>
                </td>
                <td className="py-2 pr-3">
                  {m.live ? <Pill tone="good">{t("plus.statusLive")}</Pill> : m.status === "pending_payment" ? <Pill tone="info">{t("plus.statusPending")}</Pill> : <Pill tone="neutral">{t("plus.statusEnded")}</Pill>}
                  {m.cancelled && m.live && <span className="block text-xs text-black/60">{t("plus.endsThen")}</span>}
                  {m.end_reason && <span className="block text-xs text-black/60">{t(`plus.endReason.${m.end_reason}` as MessageKey)}</span>}
                </td>
                <td className="py-2 pr-3 text-xs">{shortDateTime(m.ends_at, locale)}</td>
                <td className="py-2 pr-3">
                  {m.status === "active" && (
                    <div className="flex flex-col gap-2">
                      <ActionForm action={extendPlus} submitLabel={t("plus.extend")} tone="quiet" className="flex flex-wrap items-end gap-1 text-xs">
                        <input type="hidden" name="subscription" value={m.id} />
                        <Field label={t("plus.newEnd")} name="ends_at" type="datetime-local" required />
                      </ActionForm>
                      <ActionForm action={cancelPlus} submitLabel={t("plus.cancel")} tone="danger" className="flex flex-wrap items-end gap-1 text-xs">
                        <input type="hidden" name="subscription" value={m.id} />
                        <Field label={t("vch.reason")} name="reason" required />
                        <label className="flex items-center gap-1">
                          <input type="checkbox" name="immediately" /> {t("plus.endNow")}
                        </label>
                      </ActionForm>
                    </div>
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

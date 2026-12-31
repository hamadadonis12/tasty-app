import Link from "next/link";

import { codeLabel } from "@/lib/labels";

import { ActionForm, Field } from "@/components/action-form";
import { FigureCard } from "@/components/figure-card";
import { Dot, NOW_PILL, RestaurantHead, isOverview, type Overview } from "@/components/restaurant-head";
import { OwnerInvite } from "@/components/owner-invite";
import { ActionPanel, PageHeader } from "@/components/page";
import { RestaurantPictures } from "@/components/restaurant-pictures";
import { RestaurantStatusForm } from "@/components/restaurant-status";
import { Tabs, type TabItem, type TabLink } from "@/components/tabs";
import { Card, Empty, Pill, Table, Who } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import { mayRevealPhone } from "@/lib/contact";
import { BUSINESS_TIME_ZONE, intlTag, shortMoney } from "@/lib/format";
import { compare } from "@/lib/overview";
import { currentUser } from "@/lib/session";
import type { Restaurant } from "@/lib/types";
import type { RestaurantPictures as Pictures } from "@/lib/ad-types";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { resendInvitation } from "@/lib/invitation-actions";
import { addBranch } from "@/lib/restaurant-admin-actions";
import { setBranchAutoAccept } from "@/lib/review-actions";

export const dynamic = "force-dynamic";


type MenuPart = { currency: string; categories: { name: string; items: { id: string; name: string; price_minor: number; photo: boolean; sold_out_at: string[] }[] }[] };
type MoneyPart = {
  statements: { id: string; number: string; from: string; to: string; sales_minor: number; commission_minor: number; adjustments_minor: number; net_minor: number; status: string; paid_at: string | null; currency: string }[];
  next_statement: { amount_minor: number; reason: string; note: string | null; at: string; currency: string }[];
};
type ReviewsPart = { average: number | null; count: number; rows: { id: string; stars: number; comment: string | null; customer: string | null; branch: string | null; status: string; reply: string | null; reported: boolean; at: string }[] };
type AuditPart = { rows: { id: string; action: string; actor: string | null; reason: string | null; on_branch: boolean; at: string }[] };

const PANEL = "rounded-2xl border bg-surface p-[18px]";

function Row({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="flex items-baseline justify-between gap-4 border-b border-line py-2 text-[13px] last:border-b-0">
      <dt className="text-ink-muted">{label}</dt>
      <dd className="m-0 text-right font-semibold">{value}</dd>
    </div>
  );
}

/**
 * One restaurant, as the portal redesign draws it (Dec 2026): who they are
 * and what they are doing now at the top, the week against the week before,
 * then business details, branches and menu, people, what to watch and the
 * till. The older tools stay as tabs: branches with TastyLife's say on
 * accepting orders by itself, team and invitations, setup, pictures, status.
 */
export default async function RestaurantPage({
  params,
}: {
  params: Promise<{ restaurant: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const { restaurant: id } = await params;

  let restaurant: Restaurant;
  let pictures: Pictures | null = null;
  let overview: Overview | null = null;
  let menuPart: MenuPart | null = null;
  let moneyPart: MoneyPart | null = null;
  let reviewsPart: ReviewsPart | null = null;
  let auditPart: AuditPart | null = null;

  try {
    restaurant = await api<Restaurant>(`/admin/restaurants/${id}`);
    // The pictures and the overview are extra: if they cannot load, the rest of the page still works.
    [pictures, overview, menuPart, moneyPart, reviewsPart, auditPart] = await Promise.all([
      api<Pictures>(`/admin/restaurants/${id}/images`).catch(() => null),
      api<unknown>(`/admin/restaurants/${id}/overview`)
        .then((x) => (isOverview(x) ? x : null))
        .catch(() => null),
      api<MenuPart>(`/admin/restaurants/${id}/details/menu`).then((x) => (Array.isArray(x?.categories) ? x : null), () => null),
      api<MoneyPart>(`/admin/restaurants/${id}/details/money`).then((x) => (Array.isArray(x?.statements) ? x : null), () => null),
      api<ReviewsPart>(`/admin/restaurants/${id}/details/reviews`).then((x) => (Array.isArray(x?.rows) ? x : null), () => null),
      api<AuditPart>(`/admin/restaurants/${id}/details/audit`).then((x) => (Array.isArray(x?.rows) ? x : null), () => null),
    ]);
  } catch (error) {
    return (
      <>
        <PageHeader title={t("src_layout.restaurants")} breadcrumbs={[{ label: t("src_layout.restaurants"), href: "/restaurants" }]} />
        <LoadFailure
          what={t("src_restaurants_restaurant_page.this_restaurant")}
          detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
        />
      </>
    );
  }

  const reveal = mayRevealPhone((await currentUser())?.permissions ?? null);
  const tag = intlTag(locale);
  const date = (iso: string, opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(tag, { ...opts, timeZone: BUSINESS_TIME_ZONE }).format(new Date(iso));
  const docName = (type?: string) => (type ? t(`rkyc.type.${type}` as MessageKey) : "");
  const cur = overview?.currency ?? "CDF";

  const w = overview?.week;
  const points = (a: number | null, b: number | null, higherIsBetter: boolean) => {
    if (a === null || b === null) return null;
    // Percentage points, one decimal: 1.2% to 0.8% is "0.4 points better".
    const diff = Math.round((a - b) * 10) / 10;
    if (diff === 0) return { text: t("rsd.sameAsLastWeek"), delta: compare(0, 0, higherIsBetter) };
    const better = higherIsBetter ? diff > 0 : diff < 0;
    const size = Math.abs(diff);
    return {
      text: t(better ? "rsd.pointsBetter" : "rsd.pointsWorse", { points: new Intl.NumberFormat(tag, { maximumFractionDigits: 1 }).format(size), count: size === 1 ? 1 : 2 }),
      delta: compare(a, b, higherIsBetter),
    };
  };
  const pct = (v: number | null) => (v === null ? "—" : `${new Intl.NumberFormat(tag, { maximumFractionDigits: 1 }).format(v)}%`);
  const salesDelta = w ? compare(w.sales_minor, w.sales_before_minor, true) : null;
  const ready = w ? points(w.ready_on_time_percent, w.ready_on_time_before_percent, true) : null;
  const cancelled = w ? points(w.cancelled_percent, w.cancelled_before_percent, false) : null;

  const addBranchPanel = (
    <ActionPanel kit label={t("rsd.addBranch")} title={t("rsd.addBranch")}>
                    <ActionForm action={addBranch} submitLabel={t("rsd.addBranch")} className="grid gap-3 text-sm sm:grid-cols-2">
                      <input type="hidden" name="restaurant" value={restaurant.id} />
                      <Field label={t("rsd.branchName")} name="name" required placeholder="Limete" />
                      <Field label={t("rsd.branchPhone")} name="public_phone" placeholder="+243…" />
                      <div className="sm:col-span-2">
                        <Field label={t("rsd.branchAddress")} name="address" required />
                      </div>
                      <Field label={t("rsd.lat")} name="lat" required placeholder="-4.3250" />
                      <Field label={t("rsd.lng")} name="lng" required placeholder="15.3222" />
                      <p className="m-0 text-xs text-ink-muted sm:col-span-2">{t("rsd.branchHelp")}</p>
                    </ActionForm>
                  </ActionPanel>
  );

  return (
    <>
      <RestaurantHead restaurant={restaurant} overview={overview} reveal={reveal} t={t} locale={locale} />

      <Tabs
        label={t("page.tabs")}
        items={inDesignOrder(t("rsd.tabOverview"), [
          ...(overview && w
            ? [
                {
                  id: "overview",
                  label: t("rsd.tabOverview"),
                  content: (
                    <div className="space-y-4" data-testid="restaurant-overview">
                      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        <FigureCard
                          dark
                          label={t("rsd.salesWeek")}
                          value={shortMoney(w.sales_minor, cur, locale)}
                          change={salesDelta === null ? null : salesDelta.direction === "flat" ? t("rsd.sameAsLastWeek") : salesDelta.percent === null ? null : t("rsd.vsLastWeek", { percent: Math.abs(salesDelta.percent) })}
                          delta={salesDelta}
                          line={w.by_day.map((d) => d.sales_minor)}
                          color="#f08a24"
                        />
                        <FigureCard
                          label={t("rsd.ordersWeek")}
                          value={new Intl.NumberFormat(tag).format(w.orders)}
                          change={
                            w.accept_seconds === null
                              ? w.orders === 0
                                ? t("rsd.noOrdersYet")
                                : null
                              : w.accept_seconds < 120
                                ? t("rsd.acceptsIn", { seconds: w.accept_seconds })
                                : t("rsd.acceptsInMin", { minutes: Math.round(w.accept_seconds / 60) })
                          }
                          delta={w.accept_seconds === null ? null : { percent: null, direction: "flat", good: w.accept_seconds <= 180 }}
                          line={w.by_day.map((d) => d.orders)}
                          color="#f08a24"
                          href={`/orders?restaurant=${restaurant.id}`}
                        />
                        <FigureCard
                          label={t("rsd.readyOnTime")}
                          value={pct(w.ready_on_time_percent)}
                          change={ready?.text ?? null}
                          delta={ready?.delta ?? null}
                          line={w.by_day.some((d) => d.ready_on_time_percent !== null) ? w.by_day.map((d) => d.ready_on_time_percent ?? 0) : []}
                          color="#1b7a3a"
                        />
                        <FigureCard
                          label={t("rsd.cancelled")}
                          value={pct(w.cancelled_percent)}
                          change={cancelled?.text ?? null}
                          delta={cancelled?.delta ?? null}
                          line={w.by_day.map((d) => d.cancelled)}
                          color={cancelled?.delta?.good === false ? "#b3261e" : "#1b7a3a"}
                        />
                      </div>

                      <div className="grid items-start gap-3 lg:grid-cols-3">
                        <section className={PANEL}>
                          <div className="flex items-center justify-between gap-2">
                            <h2 className="m-0 text-base font-extrabold">{t("rsd.business")}</h2>
                            <Link href={`/restaurant-kyc/${restaurant.id}`} className="text-[13px] font-bold text-brand-text hover:underline">
                              {t("rsd.papers")}
                            </Link>
                          </div>
                          <dl className="m-0 mt-2">
                            <Row label={t("rsd.rccm")} value={overview.business.rccm ?? "—"} />
                            <Row label={t("rsd.nif")} value={overview.business.nif ?? "—"} />
                            <Row
                              label={t("rsd.contract")}
                              value={
                                overview.business.contract
                                  ? t("rsd.contractSigned", { version: overview.business.contract.version, date: date(overview.business.contract.accepted_at, { day: "numeric", month: "short", year: "numeric" }) })
                                  : t("rsd.notSigned")
                              }
                            />
                            <Row
                              label={t("rsd.commission")}
                              value={
                                overview.business.commission
                                  ? overview.business.commission.fixed_minor > 0
                                    ? t("rsd.perOrderFixed", { percent: overview.business.commission.percent, fixed: money(overview.business.commission.fixed_minor, cur) })
                                    : t("rsd.perOrder", { percent: overview.business.commission.percent })
                                  : t("rsd.notSet")
                              }
                            />
                            <Row label={t("rsd.payout")} value={overview.business.payout_account?.label ?? t("rsd.notGiven")} />
                            {overview.business.payout_weekday && <Row label={t("rsd.payoutDay")} value={weekdayName(overview.business.payout_weekday, locale)} />}
                          </dl>
                        </section>

                        <section className={PANEL}>
                          <div className="flex items-center justify-between gap-2">
                            <h2 className="m-0 text-base font-extrabold">{t("rsd.branches")}</h2>
                            {addBranchPanel}
                          </div>
                          {overview.branches.length === 0 ? (
                            <p className="m-0 mt-3 text-[13px] text-ink-muted">{t("rsd.noBranches")}</p>
                          ) : (
                            <ul className="m-0 mt-3 list-none space-y-2.5 p-0">
                              {overview.branches.map((b) => (
                                <li key={b.id} className="rounded-xl border border-line px-4 py-3">
                                  <div className="flex items-center justify-between gap-2">
                                    <p className="m-0 text-[15px] font-extrabold">{b.name}</p>
                                    <Dot className={NOW_PILL[b.now] ?? NOW_PILL.closed!}>
                                      {b.now === "busy" ? t("rsd.now_busy", { minutes: b.busy_minutes ?? 0 }) : t(`rsd.now_${b.now}` as MessageKey)}
                                    </Dot>
                                  </div>
                                  {b.address && <p className="m-0 mt-0.5 text-xs text-ink-muted">{b.address}</p>}
                                  <p className="m-0 mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs">
                                    <span className="tabular-nums">{b.hours_today ?? t("rsd.closedToday")}</span>
                                    {b.zone && <span>{t("rsd.zoneName", { zone: b.zone })}</span>}
                                    <span className="font-bold tabular-nums">{t("rsd.ordersToday", { count: b.orders_today })}</span>
                                  </p>
                                </li>
                              ))}
                            </ul>
                          )}
                          <h3 className="m-0 mt-5 text-sm font-extrabold">{t("rsd.menu")}</h3>
                          <dl className="m-0 mt-1">
                            <Row label={t("rsd.dishes")} value={t("rsd.dishesPhotos", { dishes: overview.menu.dishes, photos: overview.menu.with_photos })} />
                            <Row
                              label={t("rsd.soldOut")}
                              value={overview.menu.sold_out.length === 0 ? t("rsd.nothingSoldOut") : overview.menu.sold_out.map((s) => `${s.item} (${s.branch})`).join(", ")}
                            />
                            <Row label={t("rsd.lastChange")} value={overview.menu.last_change_at ? shortDateTime(overview.menu.last_change_at, locale) : "—"} />
                          </dl>
                        </section>

                        <section className={PANEL}>
                          <h2 className="m-0 text-base font-extrabold">{t("rsd.people")}</h2>
                          <dl className="m-0 mt-2">
                            <Row label={t("rsd.ownerLabel")} value={overview.people.owner ?? "—"} />
                            <Row label={t("rsd.managers")} value={overview.people.managers.length > 0 ? overview.people.managers.join(", ") : "—"} />
                            <Row label={t("rsd.staff")} value={t("rsd.staffCount", { count: overview.people.staff })} />
                            <Row label={t("rsd.email")} value={overview.people.owner_email ?? "—"} />
                          </dl>
                          <h3 className="m-0 mt-5 text-sm font-extrabold">{t("rsd.watch")}</h3>
                          {overview.watch.length === 0 ? (
                            <p className="m-0 mt-2 text-[13px] text-ink-muted">{t("rsd.watchNothing")}</p>
                          ) : (
                            <ul className="m-0 mt-2 list-none space-y-2 p-0">
                              {overview.watch.map((item, i) => (
                                <li key={`${item.kind}-${i}`} className="rounded-xl bg-[var(--k-warn-bg)] px-3 py-2 text-[13px] text-[var(--k-warn-text)]">
                                  {t(`rsd.w_${item.kind}` as MessageKey, {
                                    doc: docName(item.type),
                                    date: item.date ? date(item.date, { day: "numeric", month: "long" }) : "",
                                  })}
                                </li>
                              ))}
                            </ul>
                          )}
                          <h3 className="m-0 mt-5 text-sm font-extrabold">{t("rsd.integrations")}</h3>
                          <dl className="m-0 mt-1">
                            <Row
                              label={t("rsd.till")}
                              value={
                                overview.pos === null ? (
                                  <span className="font-medium text-ink-muted">{t("rsd.noTill")}</span>
                                ) : (
                                  <Dot className={overview.pos.status === "active" ? NOW_PILL.open! : overview.pos.status === "pending" ? NOW_PILL.busy! : NOW_PILL.closed!}>
                                    {["active", "pending", "disabled"].includes(overview.pos.status) ? t(`rsd.till_${overview.pos.status}` as MessageKey) : overview.pos.status}
                                    {overview.pos.environment !== "production" ? ` (${t("rsd.tillTest")})` : ""}
                                  </Dot>
                                )
                              }
                            />
                          </dl>
                        </section>
                      </div>
                    </div>
                  ),
                },
              ]
            : []),
          {
            id: "branches",
            label: t("src_restaurants_page.branches"),
            count: restaurant.branches.length,
            content: (
              <>
                <div className="flex justify-end">
                  {addBranchPanel}
                </div>
                <Card title={t("src_restaurants_page.branches")}>
                  {restaurant.branches.length === 0 ? (
                    <Empty title={t("autoAccept.noBranches")} />
                  ) : (
                    <Table
                      head={
                        <tr>
                          <th className="pr-3">{t("src_restaurants_restaurant_page.branch")}</th>
                          <th className="pr-3">{t("src_restaurants_restaurant_page.address")}</th>
                          <th className="pr-3">{t("src_restaurants_restaurant_page.open_now")}</th>
                        </tr>
                      }
                    >
                      {restaurant.branches.map((branch) => (
                        <tr key={branch.id}>
                          <td className="py-2 pr-3 font-medium">{branch.name}</td>
                          <td className="py-2 pr-3 text-black/70">{branch.address ?? "—"}</td>
                          <td className="py-2 pr-3">
                            <Pill tone={branch.is_open ? "good" : "neutral"}>{branch.is_open ? t("src_restaurants_page.yes") : t("src_restaurants_page.no")}</Pill>
                          </td>
                        </tr>
                      ))}
                    </Table>
                  )}
                </Card>

                {restaurant.branches.length > 0 && (
                  <Card title={t("autoAccept.title")} description={t("autoAccept.description")}>
                    <ul className="divide-y divide-line" data-testid="auto-accept">
                      {restaurant.branches.map((branch) => {
                        const a = branch.auto_accept;
                        return (
                          <li key={branch.id} className="grid gap-3 py-4 first:pt-0 last:pb-0 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
                            <div className="text-sm">
                              <p className="font-medium">{branch.name}</p>
                              {a && (
                                <p className="mt-1 flex flex-wrap items-center gap-2 text-xs text-black/60">
                                  <span>{t("autoAccept.now")}</span>
                                  <Pill tone={a.enabled ? "good" : "neutral"}>{a.enabled ? t("autoAccept.on") : t("autoAccept.off")}</Pill>
                                  <span>
                                    · {t("autoAccept.decidedBy")} {a.override === null ? t("autoAccept.byOwner") : t("autoAccept.byTastyLife")}
                                  </span>
                                  <span>
                                    · {t("autoAccept.ownerChoice")}: {a.owner_choice ? t("autoAccept.on") : t("autoAccept.off")}
                                  </span>
                                </p>
                              )}
                              {a?.note && <p className="mt-1 text-xs text-black/60">“{a.note}”</p>}
                            </div>
                            <ActionForm action={setBranchAutoAccept} submitLabel={t("autoAccept.save")} className="flex flex-wrap items-end gap-2 text-sm">
                              <input type="hidden" name="branch" value={branch.id} />
                              <input type="hidden" name="restaurant" value={restaurant.id} />
                              <label className="flex flex-col gap-1 text-xs text-black/60">
                                {t("autoAccept.choice")}
                                <select name="override" defaultValue={a?.override ?? "owner"} className="min-h-9 rounded-lg border px-2 text-sm text-ink">
                                  <option value="owner">{t("autoAccept.choiceOwner")}</option>
                                  <option value="on">{t("autoAccept.choiceOn")}</option>
                                  <option value="off">{t("autoAccept.choiceOff")}</option>
                                </select>
                              </label>
                              <label className="flex min-w-56 flex-1 flex-col gap-1 text-xs text-black/60">
                                {t("autoAccept.note")}
                                <input name="note" maxLength={255} defaultValue={a?.note ?? ""} className="min-h-9 rounded-lg border px-2.5 text-sm text-ink" />
                              </label>
                            </ActionForm>
                          </li>
                        );
                      })}
                    </ul>
                  </Card>
                )}
              </>
            ),
          },
          {
            id: "people",
            label: t("rsd.tabTeam"),
            count: restaurant.members.length,
            content: (
              <>
                <Card title={t("src_restaurants_restaurant_page.people")}>
                  {restaurant.members.length === 0 ? (
                    <Empty title={t("src_restaurants_restaurant_page.nobody_can_sign_in_to_the_owner_portal_f")} />
                  ) : (
                    <Table
                      head={
                        <tr>
                          <th className="pr-3">{t("src_c_owner_invite.name")}</th>
                          <th className="pr-3">{t("src_c_owner_invite.email")}</th>
                          <th className="pr-3">{t("src_restaurants_restaurant_page.role")}</th>
                          <th className="pr-3">{t("invite.column")}</th>
                        </tr>
                      }
                    >
                      {restaurant.members.map((member) => (
                        <tr key={member.email} className="align-top">
                          <td className="py-2 pr-3"><Who name={member.name} size={30} /></td>
                          <td className="py-2 pr-3 text-black/70">{member.email}</td>
                          <td className="py-2 pr-3">
                            {codeLabel(t, "role", member.role)}
                            {member.suspended && <span className="block text-xs text-red-800">{t("src_page.suspended")}</span>}
                          </td>
                          <td className="py-2 pr-3">
                            {member.has_signed_in ? (
                              <span className="text-xs text-black/60">{t("invite.signedIn")}</span>
                            ) : (
                              <>
                                <span className="block text-xs text-black/60">
                                  {member.invitation_sent_at === null
                                    ? t("invite.neverSent")
                                    : member.invitation_expired
                                      ? t("invite.expired", { when: shortDateTime(member.invitation_sent_at, locale) })
                                      : t("invite.waiting", { when: shortDateTime(member.invitation_sent_at, locale) })}
                                </span>
                                {!member.suspended && (
                                  <ActionForm action={resendInvitation} submitLabel={t("invite.resend")} tone="quiet" className="mt-1 flex flex-wrap items-center gap-2 text-sm">
                                    <input type="hidden" name="user" value={member.user_id} />
                                    <input type="hidden" name="name" value={member.name} />
                                    <input type="hidden" name="back" value={`/restaurants/${restaurant.id}`} />
                                  </ActionForm>
                                )}
                              </>
                            )}
                          </td>
                        </tr>
                      ))}
                    </Table>
                  )}
                </Card>
                <OwnerInvite restaurantId={restaurant.id} restaurantName={restaurant.name} />
              </>
            ),
          },
          ...(menuPart
            ? [
                {
                  id: "menu",
                  label: t("rsd.menu"),
                  content: (
                    <div className="space-y-3">
                      {menuPart.categories.length === 0 && <Empty title={t("rsd.noMenu")} />}
                      {menuPart.categories.map((c) => (
                        <section key={c.name} className={PANEL}>
                          <h2 className="m-0 text-base font-extrabold">{c.name}</h2>
                          <ul className="m-0 mt-2 list-none p-0">
                            {c.items.map((i) => (
                              <li key={i.id} className="flex flex-wrap items-center justify-between gap-3 border-b border-line py-2.5 text-[13px] last:border-b-0">
                                <span className="min-w-0 font-bold">{i.name}</span>
                                <span className="flex flex-wrap items-center gap-2">
                                  {!i.photo && <Dot className={NOW_PILL.busy!}>{t("rsd.noPhoto")}</Dot>}
                                  {i.sold_out_at.length > 0 && <Dot className={NOW_PILL.paused!}>{t("rsd.soldOutAt", { branches: i.sold_out_at.join(", ") })}</Dot>}
                                  <b className="tabular-nums">{money(i.price_minor, menuPart!.currency)}</b>
                                </span>
                              </li>
                            ))}
                          </ul>
                        </section>
                      ))}
                      <p className="m-0 text-xs text-ink-muted">{t("rsd.menuNote")}</p>
                    </div>
                  ),
                },
              ]
            : []),
          ...(moneyPart
            ? [
                {
                  id: "money",
                  label: t("rsd.money"),
                  content: (
                    <div className="grid items-start gap-3 lg:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)]">
                      <section className={`${PANEL} !px-0`}>
                        <h2 className="m-0 px-[18px] text-base font-extrabold">{t("rsd.statements")}</h2>
                        {moneyPart.statements.length === 0 ? (
                          <p className="m-0 mt-3 px-[18px] text-[13px] text-ink-muted">{t("rsd.noStatements")}</p>
                        ) : (
                          <div className="mt-2 overflow-x-auto">
                            <table className="w-full text-[13px]">
                              <thead>
                                <tr className="border-b border-line text-left text-xs text-ink-muted">
                                  <th className="py-2 pl-[18px] pr-3 font-semibold">{t("rsd.stPeriod")}</th>
                                  <th className="py-2 pr-3 font-semibold">{t("rsd.stSales")}</th>
                                  <th className="py-2 pr-3 font-semibold">{t("rsd.commission")}</th>
                                  <th className="py-2 pr-3 font-semibold">{t("rsd.stNet")}</th>
                                  <th className="py-2 pr-[18px] font-semibold">{t("rsd.stStatus")}</th>
                                </tr>
                              </thead>
                              <tbody>
                                {moneyPart.statements.map((st) => (
                                  <tr key={st.id} className="border-b border-line last:border-b-0">
                                    <td className="py-2.5 pl-[18px] pr-3">
                                      <b className="block">{st.number}</b>
                                      <span className="text-xs text-ink-muted">
                                        {date(st.from, { day: "numeric", month: "short" })} – {date(st.to, { day: "numeric", month: "short" })}
                                      </span>
                                    </td>
                                    <td className="py-2.5 pr-3 tabular-nums">{money(st.sales_minor, st.currency)}</td>
                                    <td className="py-2.5 pr-3 tabular-nums">{money(st.commission_minor, st.currency)}</td>
                                    <td className="py-2.5 pr-3 font-bold tabular-nums">{money(st.net_minor, st.currency)}</td>
                                    <td className="py-2.5 pr-[18px]">
                                      <Dot className={st.status === "paid" ? NOW_PILL.open! : st.status === "issued" ? NOW_PILL.busy! : NOW_PILL.closed!}>
                                        {st.status === "paid" ? t("rsd.stPaid") : st.status === "issued" ? t("rsd.stToPay") : st.status}
                                      </Dot>
                                    </td>
                                  </tr>
                                ))}
                              </tbody>
                            </table>
                          </div>
                        )}
                      </section>
                      <section className={PANEL}>
                        <h2 className="m-0 text-base font-extrabold">{t("rsd.onNext")}</h2>
                        {moneyPart.next_statement.length === 0 ? (
                          <p className="m-0 mt-3 text-[13px] text-ink-muted">{t("rsd.nothingNext")}</p>
                        ) : (
                          <ul className="m-0 mt-2 list-none p-0">
                            {moneyPart.next_statement.map((a, i) => (
                              <li key={i} className="flex items-start justify-between gap-3 border-b border-line py-2.5 text-[13px] last:border-b-0">
                                <span className="min-w-0 text-ink-muted">{a.note ?? a.reason}</span>
                                <b className={`shrink-0 tabular-nums ${a.amount_minor < 0 ? "text-[var(--k-bad-text)]" : ""}`}>{money(a.amount_minor, a.currency)}</b>
                              </li>
                            ))}
                          </ul>
                        )}
                        <Link href="/finance?status=issued" className="mt-3 inline-block text-[13px] font-bold hover:underline">
                          {t("rsd.allStatements")}
                        </Link>
                      </section>
                    </div>
                  ),
                },
              ]
            : []),
          ...(reviewsPart
            ? [
                {
                  id: "reviews",
                  label: t("rsd.reviews"),
                  content: (
                    <section className={PANEL}>
                      <h2 className="m-0 text-base font-extrabold">
                        {reviewsPart.average === null ? t("rsd.reviews") : t("rsd.ratingOf", { rating: reviewsPart.average, count: reviewsPart.count })}
                      </h2>
                      {reviewsPart.rows.length === 0 ? (
                        <p className="m-0 mt-3 text-[13px] text-ink-muted">{t("rsd.noReviews")}</p>
                      ) : (
                        <ul className="m-0 mt-2 list-none p-0">
                          {reviewsPart.rows.map((r) => (
                            <li key={r.id} className="border-b border-line py-3 text-[13px] last:border-b-0">
                              <p className="m-0 flex flex-wrap items-center gap-2">
                                <b aria-label={t("rsd.stars", { count: r.stars })} className="tracking-[1px] text-[var(--k-warn-text)]">
                                  {"★".repeat(r.stars)}
                                  <span className="text-ink-muted opacity-40">{"★".repeat(Math.max(0, 5 - r.stars))}</span>
                                </b>
                                <span className="font-bold">{r.customer ?? "—"}</span>
                                <span className="text-xs text-ink-muted">
                                  {[r.branch, date(r.at, { day: "numeric", month: "short" })].filter(Boolean).join(" · ")}
                                </span>
                                {r.reported && <Dot className={NOW_PILL.paused!}>{t("rsd.reported")}</Dot>}
                                {r.status === "hidden" && <Dot className={NOW_PILL.closed!}>{t("rsd.hidden")}</Dot>}
                              </p>
                              {r.comment && <p className="m-0 mt-1">{r.comment}</p>}
                              {r.reply && <p className="m-0 mt-1.5 rounded-[10px] bg-[var(--kit-field)] px-3 py-2 text-xs text-ink-muted">{t("rsd.replied", { reply: r.reply })}</p>}
                            </li>
                          ))}
                        </ul>
                      )}
                      <Link href="/reviews" className="mt-3 inline-block text-[13px] font-bold hover:underline">
                        {t("rsd.reportedReviews")}
                      </Link>
                    </section>
                  ),
                },
              ]
            : []),
          ...(auditPart
            ? [
                {
                  id: "audit",
                  label: t("rsd.auditLog"),
                  content: (
                    <section className={PANEL}>
                      {auditPart.rows.length === 0 ? (
                        <p className="m-0 text-[13px] text-ink-muted">{t("rsd.noAudit")}</p>
                      ) : (
                        <ul className="m-0 list-none p-0">
                          {auditPart.rows.map((a) => (
                            <li key={a.id} className="grid grid-cols-[120px_minmax(0,0.7fr)_minmax(0,1.6fr)] gap-3 border-b border-line py-2.5 text-[13px] last:border-b-0">
                              <span className="text-xs tabular-nums text-ink-muted">{shortDateTime(a.at, locale)}</span>
                              <b className="truncate">{a.actor ?? t("rsd.system")}</b>
                              <span className="min-w-0">
                                {codeLabel(t, "audit", a.action)}
                                {a.on_branch && <span className="text-ink-muted"> · {t("rsd.onBranch")}</span>}
                                {a.reason && <span className="block text-xs text-ink-muted">{a.reason}</span>}
                              </span>
                            </li>
                          ))}
                        </ul>
                      )}
                    </section>
                  ),
                },
              ]
            : []),
          ...(restaurant.setup
            ? [
                {
                  id: "setup",
                  label: t("setup.title"),
                  content: (
                    <Card title={t("setup.title")}>
                      <ul className="space-y-1 text-sm">
                        {restaurant.setup.steps.map((step) => (
                          <li key={step.key} className="flex items-center gap-2">
                            <Pill tone={step.done ? "good" : "warn"}>{step.done ? t("setup.done") : t("setup.todo")}</Pill>
                            {t(`setup.step.${step.key}`)}
                          </li>
                        ))}
                      </ul>
                      <p className="mt-3 text-sm text-black/65">
                        {restaurant.setup.submitted_at ? t("setup.submitted") : restaurant.setup.ready ? t("setup.readyNotAsked") : t("setup.notReady")}
                      </p>
                    </Card>
                  ),
                },
              ]
            : []),
          ...(pictures ? [{ id: "pictures", label: t("pictures.title"), content: <RestaurantPictures pictures={pictures} t={t} /> }] : []),
          {
            id: "status",
            label: t("src_c_restaurant_status.status"),
            content: <RestaurantStatusForm restaurantId={restaurant.id} current={restaurant.status} allowed={restaurant.allowed_statuses} />,
          },
          { id: "orders", label: t("rsd.tabOrders"), href: `/orders?restaurant=${restaurant.id}` },
          overview?.pos
            ? { id: "integrations", label: t("rsd.integrations"), href: `/integrations/${overview.pos.id}` }
            : {
                id: "integrations",
                label: t("rsd.integrations"),
                content: (
                  <Card title={t("rsd.tillTitle")}>
                    <p className="m-0 text-sm text-ink-muted">{t("rsd.tillNone")}</p>
                    <ul className="m-0 mt-3 list-none divide-y divide-line p-0">
                      {restaurant.branches.map((b) => (
                        <li key={b.id} className="flex flex-wrap items-center justify-between gap-2 py-2.5 text-sm">
                          <span className="font-bold">{b.name}</span>
                          <span className="flex items-center gap-3">
                            <Pill tone="neutral">{t("rsd.notConnected")}</Pill>
                            <Link href={`/integrations?branch=${b.id}#connect`} className="font-semibold underline underline-offset-2">
                              {t("rsd.connectTill")}
                            </Link>
                          </span>
                        </li>
                      ))}
                    </ul>
                  </Card>
                ),
              },
          { id: "documents", label: t("rsd.tabDocuments"), href: `/restaurant-kyc/${restaurant.id}` },
        ])}
      />
    </>
  );
}

/**
 * The restaurant's tabs in the order the portal redesign draws them:
 * Overview, Branches, Menu, Orders, Money, Integrations, Documents, Team,
 * Reviews, Audit log. The setup checklist and the status form sit at the
 * end of Overview, and the cover photo and logo under Menu, so the row
 * keeps the design's ten tabs.
 */
const DESIGN_ORDER = ["overview", "branches", "menu", "orders", "money", "integrations", "documents", "people", "reviews", "audit"];

function inDesignOrder(overviewLabel: string, entries: (TabItem | TabLink)[]): (TabItem | TabLink)[] {
  const byId = new Map(entries.map((e) => [e.id, e]));
  const folded = (id: string) => {
    const e = byId.get(id);
    return e && "content" in e ? e.content : null;
  };
  const extend = (id: string, extra: React.ReactNode[]) => {
    const more = extra.filter(Boolean);
    if (more.length === 0) return;
    const e = byId.get(id);
    const body = more.map((m, i) => <div key={i}>{m}</div>);
    byId.set(id, e && "content" in e ? { ...e, content: <>{e.content}{body}</> } : { id, label: overviewLabel, content: <>{body}</> });
  };
  // The cover and logo go under Menu; without a menu they join Overview.
  const pictures = folded("pictures");
  if (byId.has("menu")) extend("menu", [pictures]);
  extend("overview", [folded("setup"), folded("status"), byId.has("menu") ? null : pictures]);
  return DESIGN_ORDER.map((id) => byId.get(id)).filter((e): e is TabItem | TabLink => e !== undefined);
}

/** "Monday": the day statements are made (1 = Monday). */
function weekdayName(day: number, locale: string): string {
  const tag = locale === "fr" ? "fr-FR" : "en-GB";
  const name = new Intl.DateTimeFormat(tag, { weekday: "long", timeZone: "UTC" }).format(new Date(`2024-01-0${Math.min(7, Math.max(1, day))}T12:00:00Z`));
  return name.charAt(0).toUpperCase() + name.slice(1);
}

import Link from "next/link";

import { codeLabel } from "@/lib/labels";

import { ActionForm } from "@/components/action-form";
import { FigureCard } from "@/components/figure-card";
import { Popover } from "@/components/menus";
import { OwnerInvite } from "@/components/owner-invite";
import { PageHeader } from "@/components/page";
import { RestaurantPictures } from "@/components/restaurant-pictures";
import { RestaurantStatusForm } from "@/components/restaurant-status";
import { RevealPhone } from "@/components/reveal-phone";
import { Tabs } from "@/components/tabs";
import { Card, Empty, Pill, Table, Who, initials } from "@/components/ui";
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
import { setBranchAutoAccept } from "@/lib/review-actions";

export const dynamic = "force-dynamic";

type Day = { date: string; orders: number; sales_minor: number; cancelled: number; ready_on_time_percent: number | null };
type Overview = {
  now: string;
  health: number | null;
  rating: number | null;
  cuisine: string | null;
  zones: string[];
  owner_phone_masked: string | null;
  currency: string;
  since: string | null;
  week: {
    sales_minor: number;
    sales_before_minor: number;
    orders: number;
    orders_before: number;
    accept_seconds: number | null;
    ready_on_time_percent: number | null;
    ready_on_time_before_percent: number | null;
    cancelled_percent: number | null;
    cancelled_before_percent: number | null;
    by_day: Day[];
  };
  business: {
    rccm: string | null;
    nif: string | null;
    contract: { version: number; accepted_at: string } | null;
    commission: { percent: number; fixed_minor: number } | null;
    payout_account: { label: string | null; method: string | null } | null;
  };
  branches: { id: string; name: string; address: string | null; now: string; busy_minutes: number | null; hours_today: string | null; zone: string | null; orders_today: number }[];
  menu: { dishes: number; with_photos: number; sold_out: { item: string; branch: string }[]; last_change_at: string | null };
  people: { owner: string | null; owner_email: string | null; managers: string[]; staff: number };
  watch: { kind: string; type?: string; date?: string }[];
  pos: { status: string; environment: string; store_status: string | null } | null;
};

/** The overview's shape, checked: anything else is treated as not loaded. */
function isOverview(x: unknown): x is Overview {
  const o = x as Overview | null;
  return !!o && typeof o === "object" && !!o.week && Array.isArray(o.week.by_day) && Array.isArray(o.branches) && !!o.menu && !!o.people && Array.isArray(o.watch);
}

const NOW_PILL: Record<string, string> = {
  open: "bg-[#e4f3e8] text-[#1b6b34]",
  busy: "bg-[#fff0dd] text-[#9a4d00]",
  paused: "bg-[#fce8e6] text-[#b3261e]",
  closed: "bg-[#efebe6] text-[#4a4540]",
  pending: "bg-[#fff0dd] text-[#9a4d00]",
  suspended: "bg-[#fce8e6] text-[#b3261e]",
};
const PANEL = "rounded-2xl border bg-surface p-[18px]";

function Dot({ className, children }: { className: string; children: React.ReactNode }) {
  return (
    <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-[3px] text-xs font-bold ${className}`}>
      <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
      {children}
    </span>
  );
}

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

  try {
    restaurant = await api<Restaurant>(`/admin/restaurants/${id}`);
    // The pictures and the overview are extra: if they cannot load, the rest of the page still works.
    [pictures, overview] = await Promise.all([
      api<Pictures>(`/admin/restaurants/${id}/images`).catch(() => null),
      api<unknown>(`/admin/restaurants/${id}/overview`)
        .then((x) => (isOverview(x) ? x : null))
        .catch(() => null),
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
  const active = restaurant.status === "active";
  const now = overview?.now ?? restaurant.status;
  const nowLabel =
    now === "open" || now === "paused" || now === "closed"
      ? t(`rsd.now_${now}` as MessageKey)
      : now === "busy"
        ? t("rst.now_busy")
        : codeLabel(t, "restaurantStatusName", now);
  const zones = overview?.zones ?? [];
  const zoneText = zones.length <= 1 ? (zones[0] ?? null) : t("rsd.and", { a: zones.slice(0, -1).join(", "), b: zones[zones.length - 1]! });
  const subtitle = [
    overview?.cuisine ?? null,
    zoneText,
    overview?.since ? t("rsd.since", { date: date(overview.since, { month: "long", year: "numeric" }) }) : null,
    overview?.people.owner ? t("rsd.owner", { name: overview.people.owner }) + (overview.owner_phone_masked ? `, ${overview.owner_phone_masked}` : "") : null,
  ].filter(Boolean);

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

  return (
    <>
      <PageHeader
        title={restaurant.name}
        breadcrumbs={[{ label: t("src_layout.restaurants"), href: "/restaurants" }]}
        leading={
          <span aria-hidden="true" className="grid h-16 w-16 shrink-0 place-items-center rounded-2xl bg-[#ffe6cc] text-[22px] font-extrabold text-[#9a4d00]">
            {initials(restaurant.name)}
          </span>
        }
        badges={
          <>
            <Dot className={NOW_PILL[now] ?? NOW_PILL.closed!}>{nowLabel}</Dot>
            {overview?.health != null && (
              <Dot className={overview.health >= 90 ? "bg-[#e6effc] text-[#1d4f8c]" : overview.health >= 80 ? "bg-[#fff0dd] text-[#9a4d00]" : "bg-[#fce8e6] text-[#b3261e]"}>
                {t("rst.health")} {overview.health}
              </Dot>
            )}
          </>
        }
        description={subtitle.length > 0 ? subtitle.join(" · ") : undefined}
        actions={
          <>
            <Popover label={t("rsd.callOwner")} width="w-72" buttonClassName="tl-btn-quiet !h-10 !rounded-xl" button={t("rsd.callOwner")}>
              <div className="space-y-2 p-2 text-[13px]">
                {overview?.people.owner ? (
                  <>
                    <p className="m-0 font-bold">{overview.people.owner}</p>
                    <RevealPhone masked={overview.owner_phone_masked} target="restaurant_owner" id={restaurant.id} allowed={reveal} />
                    <p className="m-0 text-xs text-ink-muted">{t("rsd.callOwnerText")}</p>
                  </>
                ) : (
                  <p className="m-0 text-ink-muted">{t("rsd.noOwner")}</p>
                )}
              </div>
            </Popover>
            <a
              href="#status"
              className={active ? "inline-flex h-10 items-center rounded-xl bg-[#b3261e] px-4 text-[13px] font-bold text-white hover:bg-[#9c2019]" : "tl-btn-quiet !h-10 !rounded-xl inline-flex items-center"}
            >
              {active ? t("rsd.pause") : t("rsd.changeStatus")}
            </a>
          </>
        }
      />

      {/* The second step after an approved application (staging report, finding 9). */}
      {restaurant.status === "pending" && (
        <div role="note" className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
          <p className="font-medium">{t("restaurant.pendingTitle")}</p>
          <p className="mt-1">
            {restaurant.setup?.submitted_at
              ? t("restaurant.pendingAsked")
              : restaurant.branches.length === 0
                ? t("restaurant.pendingNoBranch")
                : t("restaurant.pendingSetup")}
          </p>
        </div>
      )}
      {restaurant.status_reason && <p className="m-0 text-sm text-ink-muted">{restaurant.status_reason}</p>}

      <Tabs
        label={t("page.tabs")}
        links={[
          { href: `/orders?restaurant=${restaurant.id}`, label: t("rsd.tabOrders") },
          { href: `/restaurant-kyc/${restaurant.id}`, label: t("rsd.tabDocuments") },
        ]}
        items={[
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
                          </dl>
                        </section>

                        <section className={PANEL}>
                          <h2 className="m-0 text-base font-extrabold">{t("rsd.branches")}</h2>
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
                            {overview.people.managers.length > 0 && <Row label={t("rsd.managers")} value={overview.people.managers.join(", ")} />}
                            <Row label={t("rsd.staff")} value={t("rsd.staffCount", { count: overview.people.staff })} />
                            <Row label={t("rsd.email")} value={overview.people.owner_email ?? "—"} />
                          </dl>
                          <h3 className="m-0 mt-5 text-sm font-extrabold">{t("rsd.watch")}</h3>
                          {overview.watch.length === 0 ? (
                            <p className="m-0 mt-2 text-[13px] text-ink-muted">{t("rsd.watchNothing")}</p>
                          ) : (
                            <ul className="m-0 mt-2 list-none space-y-2 p-0">
                              {overview.watch.map((item, i) => (
                                <li key={`${item.kind}-${i}`} className="rounded-xl bg-[#fff4e5] px-3 py-2 text-[13px] text-[#8a4a00]">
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
                          <th className="pr-3">{t("src_drivers_driver_page.dispatch_cell")}</th>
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
                          <td className="py-2 pr-3 text-black/60">{branch.h3_cell ?? "—"}</td>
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
        ]}
      />
    </>
  );
}

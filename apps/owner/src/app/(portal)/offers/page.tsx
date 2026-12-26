import { ApiError, api, apiPage, money } from "@/lib/api";
import { shortDateTime } from "@/lib/format";
import { Empty, ErrorPanel, Pill, ReadOnlyNotice, PageHeader } from "@/components/ui";
import { OfferChange, OfferEditor, OfferStateButtons } from "@/components/offers";
import { myPermissions, ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Menu } from "@/lib/types";
import type { Offer, OffersMeta } from "@/lib/portal-types";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";

export const dynamic = "force-dynamic";

const STATE_TONE = { active: "good", scheduled: "info", paused: "warn", stopped: "neutral", expired: "neutral" } as const;

/**
 * Offers the restaurant runs itself (restaurant portal, "Offers"): a
 * percentage or amount off, free delivery, buy X get Y, with a minimum order,
 * happy hours, dates and limits. Customers find them in Deals and on the
 * menu; checkout applies the best one by itself. The restaurant pays for
 * them: the money comes off its statement.
 */
export default async function OffersPage() {
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);

  if (branch.isAll) {
    return (
      <>
        <h1 className="tl-title">{t("offers.title")}</h1>
        <ReadOnlyNotice text={t("common.readOnlyNotice")} />
        <Empty title={t("common.chooseBranch")} detail={t("offers.allBranchesDetail")} />
      </>
    );
  }

  const permissions = await myPermissions();
  if (permissions !== null && !permissions.includes("owner.menu.manage")) {
    return <ErrorPanel title={t("offers.title")} detail={t("offers.notAllowed")} />;
  }

  let offers: Offer[];
  let meta: OffersMeta;
  let menu: Menu;

  try {
    const [list, menuAnswer] = await Promise.all([
      apiPage<Offer>(`/owner/branches/${branch.id}/offers`),
      api<Menu>(`/owner/branches/${branch.id}/menu`),
    ]);
    offers = list.items;
    meta = {
      require_approval: list.meta.require_approval === true,
      whole_restaurant_allowed: list.meta.whole_restaurant_allowed === true,
    };
    menu = menuAnswer;
  } catch (error) {
    return <ErrorPanel title={t("offers.loadFailed")} detail={error instanceof ApiError ? error.message : t("common.unknownError")} />;
  }

  const categories = menu.categories.map((c) => ({ id: c.id, name: c.name }));
  const items = menu.categories.flatMap((c) => c.items.map((i) => ({ id: i.id, name: `${i.name} · ${c.name}` })));
  const currency = (menu as { branch?: { currency?: string } }).branch?.currency ?? "CDF";
  const editor = { branchId: branch.id, categories, items, currency, wholeRestaurantAllowed: meta.whole_restaurant_allowed, requireApproval: meta.require_approval };

  /** The tile on each offer: what it gives, at a glance. */
  const tile = (offer: Offer): { text: string; tone: string } => {
    if (offer.kind === "percent") return { text: `−${Math.round(offer.percent_bps / 100)}%`, tone: "bg-brand-soft text-brand-text" };
    if (offer.kind === "fixed") return { text: `−${money(offer.amount_minor, offer.currency)}`, tone: "bg-brand-soft text-brand-text" };
    if (offer.kind === "free_delivery") return { text: t("offers.tileFreeDelivery"), tone: "bg-info-soft text-info" };
    return { text: `${offer.buy_quantity + offer.get_quantity} / ${offer.buy_quantity}`, tone: "bg-muted text-ink" };
  };

  return (
    <>
      <PageHeader title={t("offers.title")} detail={t("offers.intro")} />

      <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_26rem]">
        <section aria-label={t("offers.yours")} className="space-y-3">
          {offers.length === 0 ? (
            <Empty title={t("offers.none")} detail={t("offers.noneDetail")} />
          ) : (
            offers.map((offer) => {
              const badge = tile(offer);
              const muted = offer.state === "stopped" || offer.state === "expired" || offer.review_status === "rejected";
              const share = offer.max_uses_total ? Math.min(100, Math.round((offer.uses_count / offer.max_uses_total) * 100)) : null;
              return (
                <article key={offer.id} className="rounded-panel border bg-surface p-4">
                  <div className="flex flex-wrap items-center gap-4">
                    <span
                      aria-hidden="true"
                      className={`flex h-[4.5rem] w-[4.5rem] shrink-0 items-center justify-center rounded-xl px-1 text-center text-lg font-extrabold leading-tight ${muted ? "bg-muted text-ink-muted" : badge.tone}`}
                    >
                      {badge.text}
                    </span>
                    <div className="min-w-0 flex-1">
                      <p className={`font-extrabold ${muted ? "text-ink-muted" : "text-ink"}`}>{offer.customer_text.headline || offer.name}</p>
                      <p className="text-sm text-ink-muted">
                        {[
                          offer.branch ? offer.branch.name : t("offers.everyBranch"),
                          offer.ends_at ? t("offers.until", { date: shortDateTime(offer.ends_at, locale) }) : t("offers.noEnd"),
                          ...offer.customer_text.conditions,
                        ].join(" · ")}
                      </p>
                      {offer.review_status === "rejected" && offer.review_note && (
                        <p className="text-sm text-danger">{t("offers.rejectedWhy", { note: offer.review_note })}</p>
                      )}
                      {share !== null && (
                        <span aria-hidden="true" className="mt-2 block h-1.5 rounded-full bg-muted">
                          <span className="block h-full rounded-full bg-brand" style={{ width: `${share}%` }} />
                        </span>
                      )}
                      <p className="mt-1 text-xs text-ink-muted">
                        {offer.max_uses_total === null
                          ? t("offers.used", { count: offer.uses_count })
                          : t("offers.usedOf", { count: offer.uses_count, max: offer.max_uses_total })}
                        {offer.max_discount_minor !== null && offer.kind === "percent" && <> · {t("offers.cap", { amount: money(offer.max_discount_minor, offer.currency) })}</>}
                        {" · "}
                        <span title={offer.name}>{offer.name}</span>
                      </p>
                    </div>
                    <div className="flex shrink-0 flex-wrap items-center gap-2">
                      {offer.review_status === "pending" ? (
                        <Pill tone="warn">{t("offers.review.pending")}</Pill>
                      ) : offer.review_status === "rejected" ? (
                        <Pill tone="bad">{t("offers.review.rejected")}</Pill>
                      ) : offer.live_now ? (
                        <Pill tone="good">{t("offers.liveNow")}</Pill>
                      ) : (
                        <Pill tone={STATE_TONE[offer.state]}>{t(`offers.state.${offer.state}` as MessageKey)}</Pill>
                      )}
                    </div>
                  </div>
                  <div className="mt-3 flex flex-wrap items-start gap-2 border-t border-line pt-3">
                    <OfferStateButtons branchId={branch.id} offer={offer} />
                    <OfferChange {...editor} offer={offer} />
                  </div>
                </article>
              );
            })
          )}
        </section>

        <section id="new-offer" aria-labelledby="new-offer-title" className="scroll-mt-28 rounded-panel border bg-surface p-5 xl:sticky xl:top-[calc(var(--tl-topbar-height)+1.5rem)]">
          <h2 id="new-offer-title" className="mb-3 text-lg font-extrabold text-ink">
            {t("offers.new")}
          </h2>
          <OfferEditor {...editor} />
        </section>
      </div>
    </>
  );
}

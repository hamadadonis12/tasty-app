import { ApiError, api, apiPage, money } from "@/lib/api";
import { shortDateTime } from "@/lib/format";
import { Card, Empty, ErrorPanel, Pill, ReadOnlyNotice, PageHeader } from "@/components/ui";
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

  return (
    <>
      <PageHeader
        title={t("offers.titleFor", { branch: branch.name })}
        detail={t("offers.intro")}
        actions={
          <a href="#new-offer" className="inline-flex min-h-10 items-center rounded-control bg-ink px-4 text-sm font-semibold text-surface hover:opacity-90">
            {t("offers.new")}
          </a>
        }
      />

      <div className="space-y-5">
        <Card title={t("offers.yours")}>
        {offers.length === 0 ? (
          <Empty title={t("offers.none")} detail={t("offers.noneDetail")} />
        ) : (
          <ul className="divide-y divide-line">
            {offers.map((offer) => (
              <li key={offer.id} className="space-y-2 py-4">
                <div className="flex flex-wrap items-center gap-2">
                  <p className="font-semibold">{offer.name}</p>
                  <Pill tone={STATE_TONE[offer.state]}>{t(`offers.state.${offer.state}` as MessageKey)}</Pill>
                  {offer.review_status === "pending" && <Pill tone="warn">{t("offers.review.pending")}</Pill>}
                  {offer.review_status === "rejected" && <Pill tone="bad">{t("offers.review.rejected")}</Pill>}
                  {offer.live_now && <Pill tone="good">{t("offers.liveNow")}</Pill>}
                  <span className="text-xs text-black/65">{offer.branch ? offer.branch.name : t("offers.everyBranch")}</span>
                </div>
                <p className="text-sm">
                  <span className="font-medium">{offer.customer_text.headline}</span>
                  {offer.customer_text.conditions.length > 0 && (
                    <span className="text-black/65"> · {offer.customer_text.conditions.join(" · ")}</span>
                  )}
                </p>
                {offer.review_status === "rejected" && offer.review_note && (
                  <p className="text-sm text-red-800">{t("offers.rejectedWhy", { note: offer.review_note })}</p>
                )}
                <p className="text-xs text-black/65">
                  {t("offers.dates", {
                    start: shortDateTime(offer.starts_at, locale),
                    end: offer.ends_at ? shortDateTime(offer.ends_at, locale) : t("offers.noEnd"),
                  })}
                  {" · "}
                  {offer.max_uses_total === null
                    ? t("offers.used", { count: offer.uses_count })
                    : t("offers.usedOf", { count: offer.uses_count, max: offer.max_uses_total })}
                  {offer.max_discount_minor !== null && offer.kind === "percent" && (
                    <> · {t("offers.cap", { amount: money(offer.max_discount_minor, offer.currency) })}</>
                  )}
                </p>
                <div className="flex flex-wrap items-start gap-2">
                  <OfferStateButtons branchId={branch.id} offer={offer} />
                  <OfferChange {...editor} offer={offer} />
                </div>
              </li>
            ))}
          </ul>
        )}
        </Card>

        <div id="new-offer" className="scroll-mt-28">
          <Card title={t("offers.new")}>
            <OfferEditor {...editor} />
          </Card>
        </div>
      </div>
    </>
  );
}

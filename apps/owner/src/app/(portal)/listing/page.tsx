import { ActionForm } from "@/components/action-form";
import { Card, Empty, ErrorPanel, Stat } from "@/components/ui";
import { ApiError, api, apiPage } from "@/lib/api";
import { saveDistrict, saveListing } from "@/lib/catalogue-actions";
import type { Profile, Review } from "@/lib/catalogue-types";
import { shortDate } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { ownedRestaurants, selectedBranch } from "@/lib/session";

export const dynamic = "force-dynamic";

/**
 * How customers find the restaurant: the cuisines and tags it is listed
 * under, each branch's district, and what customers said (audit G-111).
 * The lists come from TastyLife; the restaurant chooses from them.
 */
export default async function ListingPage() {
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);
  const restaurant = restaurants.find((r) => r.branches.some((b) => b.id === branch.id)) ?? restaurants[0];

  let profile: Profile;
  let reviews: Review[];

  try {
    [profile, { items: reviews }] = await Promise.all([
      api<Profile>(`/owner/restaurants/${restaurant.id}/profile`),
      apiPage<Review>(`/owner/restaurants/${restaurant.id}/ratings`),
    ]);
  } catch (error) {
    return <ErrorPanel title={t("listing.loadFailed")} detail={error instanceof ApiError ? error.message : t("common.unknownError")} />;
  }

  return (
    <>
      <h1 className="text-xl font-semibold">{t("listing.title", { restaurant: restaurant.name })}</h1>

      <Card title={t("listing.howListed")}>
        <ActionForm action={saveListing} submitLabel={t("common.save")} className="space-y-4 text-sm">
          <input type="hidden" name="restaurant" value={restaurant.id} />
          <fieldset>
            <legend className="font-semibold">{t("listing.cuisines", { max: profile.limits.cuisines })}</legend>
            <div className="mt-2 flex flex-wrap gap-3">
              {profile.cuisines.map((c) => (
                <label key={c.code} className="flex min-h-11 items-center gap-2 rounded-xl border border-black/10 px-3">
                  <input type="checkbox" name="cuisines" value={c.code} defaultChecked={c.selected} /> {c.name}
                </label>
              ))}
            </div>
          </fieldset>
          <fieldset>
            <legend className="font-semibold">{t("listing.tags", { max: profile.limits.tags })}</legend>
            <div className="mt-2 flex flex-wrap gap-3">
              {profile.tags.map((tag) => (
                <label key={tag.code} className="flex min-h-11 items-center gap-2 rounded-xl border border-black/10 px-3">
                  <input type="checkbox" name="tags" value={tag.code} defaultChecked={tag.selected} /> {tag.name}
                </label>
              ))}
            </div>
          </fieldset>
        </ActionForm>
      </Card>

      <Card title={t("listing.districts")}>
        <p className="mb-3 text-sm text-black/70">{t("listing.districtsNote", { city: profile.city?.name ?? "" })}</p>
        <div className="space-y-2">
          {profile.branches.map((b) => (
            <ActionForm key={b.id} action={saveDistrict} submitLabel={t("common.save")} quiet>
              <input type="hidden" name="branch" value={b.id} />
              <label className="flex flex-col">
                <span className="text-black/65">{b.name}</span>
                <select name="district" defaultValue={b.district_id ?? ""} className="min-h-11 rounded-xl border border-black/15 bg-white px-3">
                  <option value="">{t("listing.noDistrict")}</option>
                  {profile.districts.map((d) => (
                    <option key={d.id} value={d.id}>
                      {d.name}
                    </option>
                  ))}
                </select>
              </label>
            </ActionForm>
          ))}
        </div>
      </Card>

      <Card title={t("listing.reviews")}>
        <div className="mb-3 grid gap-3 sm:grid-cols-2">
          <Stat
            label={t("listing.average")}
            value={profile.rating.average === null ? t("listing.noRatingYet") : `${profile.rating.average.toFixed(1)} / 5`}
            hint={t("listing.ratingCount", { count: profile.rating.count })}
          />
        </div>
        {reviews.length === 0 ? (
          <Empty title={t("listing.noReviews")} />
        ) : (
          <ul className="divide-y divide-black/5 text-sm">
            {reviews.map((r) => (
              <li key={r.id} className="py-2">
                <span className="font-semibold">{"★".repeat(r.score)}{"☆".repeat(5 - r.score)}</span>{" "}
                <span className="text-black/60">{r.order_reference} · {r.branch} · {shortDate(r.created_at, locale)}</span>
                {r.comment && <p className="mt-1">{r.comment}</p>}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </>
  );
}

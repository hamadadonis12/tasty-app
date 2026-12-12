import { ActionForm } from "@/components/action-form";
import type { FormResult } from "@/lib/catalogue-actions";
import { Card, Empty, ErrorPanel, Stat } from "@/components/ui";
import { ApiError, api, apiPage } from "@/lib/api";
import {
  removeBranchCover,
  removeRestaurantPicture,
  saveDistrict,
  saveListing,
  uploadBranchCover,
  uploadRestaurantPicture,
} from "@/lib/catalogue-actions";
import type { Profile, RestaurantPictures, Review } from "@/lib/catalogue-types";
import { shortDate } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { ownedRestaurants, selectedBranch } from "@/lib/session";

export const dynamic = "force-dynamic";

/**
 * How customers find the restaurant: its cover photo and logo (owner
 * request, like HungerStation), the cuisines and tags it is listed under,
 * each branch's district, and what customers said (audit G-111).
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
  let pictures: RestaurantPictures;

  try {
    [profile, { items: reviews }, pictures] = await Promise.all([
      api<Profile>(`/owner/restaurants/${restaurant.id}/profile`),
      apiPage<Review>(`/owner/restaurants/${restaurant.id}/ratings`),
      api<RestaurantPictures>(`/owner/restaurants/${restaurant.id}/images`),
    ]);
  } catch (error) {
    return <ErrorPanel title={t("listing.loadFailed")} detail={error instanceof ApiError ? error.message : t("common.unknownError")} />;
  }

  return (
    <>
      <h1 className="text-xl font-semibold">{t("listing.title", { restaurant: restaurant.name })}</h1>

      <Card title={t("pictures.title")}>
        <p className="mb-3 text-sm text-black/70">
          {t("pictures.note", {
            width: pictures.limits.cover.min_width,
            height: pictures.limits.cover.min_height,
            logo: pictures.limits.logo.min_width,
            size: Math.round(pictures.limits.max_kilobytes / 1024),
          })}
        </p>
        <div className="grid gap-4 sm:grid-cols-2">
          <PictureSlot
            label={t("pictures.cover")}
            url={pictures.cover_url}
            wide
            emptyText={t("pictures.noCover")}
            uploadLabel={pictures.cover_url ? t("pictures.replace") : t("pictures.upload")}
            removeLabel={t("pictures.remove")}
            upload={uploadRestaurantPicture}
            remove={removeRestaurantPicture}
            hidden={{ restaurant: restaurant.id, kind: "cover" }}
          />
          <PictureSlot
            label={t("pictures.logo")}
            url={pictures.logo_url}
            emptyText={t("pictures.noLogo")}
            uploadLabel={pictures.logo_url ? t("pictures.replace") : t("pictures.upload")}
            removeLabel={t("pictures.remove")}
            upload={uploadRestaurantPicture}
            remove={removeRestaurantPicture}
            hidden={{ restaurant: restaurant.id, kind: "logo" }}
          />
        </div>
        {pictures.branches.length > 1 && (
          <div className="mt-4 space-y-3">
            <h3 className="text-sm font-semibold">{t("pictures.branchCovers")}</h3>
            <p className="text-sm text-black/70">{t("pictures.branchNote")}</p>
            {pictures.branches.map((b) => (
              <PictureSlot
                key={b.id}
                label={b.name}
                url={b.cover_url}
                wide
                emptyText={t("pictures.usesRestaurantCover")}
                uploadLabel={b.cover_url ? t("pictures.replace") : t("pictures.upload")}
                removeLabel={t("pictures.remove")}
                upload={uploadBranchCover}
                remove={removeBranchCover}
                hidden={{ branch: b.id }}
              />
            ))}
          </div>
        )}
      </Card>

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

type PictureAction = (state: FormResult | null, form: FormData) => Promise<FormResult>;

/** One picture: what customers see now, a file to replace it, and a way to remove it. */
function PictureSlot({
  label,
  url,
  wide = false,
  emptyText,
  uploadLabel,
  removeLabel,
  upload,
  remove,
  hidden,
}: {
  label: string;
  url: string | null;
  wide?: boolean;
  emptyText: string;
  uploadLabel: string;
  removeLabel: string;
  upload: PictureAction;
  remove: PictureAction;
  hidden: Record<string, string>;
}) {
  const fields = Object.entries(hidden).map(([name, value]) => <input key={name} type="hidden" name={name} value={value} />);

  return (
    <div className="space-y-2 text-sm">
      <p className="font-semibold">{label}</p>
      {url ? (
        // eslint-disable-next-line @next/next/no-img-element
        <img src={url} alt={label} className={wide ? "aspect-video w-full max-w-md rounded-xl object-cover" : "h-24 w-24 rounded-xl border border-black/10 object-contain"} />
      ) : (
        <p className="rounded-xl border border-dashed border-black/20 p-3 text-black/60">{emptyText}</p>
      )}
      <ActionForm action={upload} submitLabel={uploadLabel} quiet>
        {fields}
        <input type="file" name="image" accept="image/jpeg,image/png,image/webp" aria-label={label} className="text-sm" />
      </ActionForm>
      {url && (
        <ActionForm action={remove} submitLabel={removeLabel} quiet>
          {fields}
        </ActionForm>
      )}
    </div>
  );
}

import { ActionForm } from "@/components/action-form";
import { LimitedChoices } from "@/components/limited-choices";
import type { FormResult } from "@/lib/catalogue-actions";
import { Card, Empty, ErrorPanel, Stat, PageHeader } from "@/components/ui";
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
      <PageHeader title={t("listing.pageTitle")} detail={t("listing.pageDetail", { restaurant: restaurant.name })} />

      <div className="grid items-start gap-5 xl:grid-cols-[minmax(0,1fr)_21rem] [&>*]:min-w-0">
      <div className="space-y-5">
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
          <LimitedChoices name="cuisines" legend={t("listing.cuisines", { max: profile.limits.cuisines })} max={profile.limits.cuisines} options={profile.cuisines} />
          <LimitedChoices name="tags" legend={t("listing.tags", { max: profile.limits.tags })} max={profile.limits.tags} options={profile.tags} />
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
                <select name="district" defaultValue={b.district_id ?? ""} className="min-h-10 rounded-control border border-line-strong bg-surface px-3">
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
          <ul className="divide-y divide-line text-sm">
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
      </div>

      <AppPreview
        title={t("listing.preview")}
        name={restaurant.name}
        cover={pictures.cover_url}
        logo={pictures.logo_url}
        cuisines={profile.cuisines.filter((c) => c.selected).map((c) => c.name)}
        tags={profile.tags.filter((c) => c.selected).map((c) => c.name)}
        rating={profile.rating.average}
        district={profile.districts.find((d) => d.id === profile.branches.find((b) => b.id === branch.id)?.district_id)?.name ?? profile.city?.name ?? ""}
        noRating={t("listing.newOnTastyLife")}
        hint={t("listing.previewHint")}
      />
      </div>
    </>
  );
}

/**
 * The restaurant's card as customers see it in the app, drawn from what is
 * saved now (pictures as backgrounds, so the page's own pictures stay the
 * only images on it).
 */
function AppPreview({
  title,
  name,
  cover,
  logo,
  cuisines,
  tags,
  rating,
  district,
  noRating,
  hint,
}: {
  title: string;
  name: string;
  cover: string | null;
  logo: string | null;
  cuisines: string[];
  tags: string[];
  rating: number | null;
  district: string;
  noRating: string;
  hint: string;
}) {
  return (
    <aside aria-label={title} className="rounded-[1.25rem] border border-line bg-surface p-5 xl:sticky xl:top-[calc(var(--tl-topbar-height)+1.5rem)]">
      <h2 className="text-[1.0625rem] font-semibold text-ink">{title}</h2>
      <div className="mx-auto mt-4 w-[15.5rem] rounded-[2.25rem] border-[6px] border-[#1f1a14] bg-[#1f1a14] shadow-xl">
        <div className="overflow-hidden rounded-[1.8rem] bg-[#fcf9f8] text-[#1c1b1b]">
          <div
            aria-hidden="true"
            className="relative h-32 bg-[linear-gradient(135deg,#3a2410,#ff9930)] bg-cover bg-center"
            style={cover ? { backgroundImage: `url("${cover}")` } : undefined}
          >
            <span
              className="absolute -bottom-6 left-4 inline-flex h-12 w-12 items-center justify-center rounded-xl border-2 border-white bg-[#1f1a14] bg-cover bg-center text-sm font-bold text-[#ff9930] shadow"
              style={logo ? { backgroundImage: `url("${logo}")` } : undefined}
            >
              {logo ? "" : name.slice(0, 2).toUpperCase()}
            </span>
          </div>
          <div className="px-4 pb-5 pt-8">
            <p className="text-[0.95rem] font-bold leading-tight">{name}</p>
            <p className="mt-0.5 text-[0.7rem] text-[#6b6b6b]">{[cuisines.join(", "), district].filter(Boolean).join(" · ")}</p>
            <div className="mt-3 flex gap-1.5 text-[0.65rem]">
              <span className="rounded-lg bg-[#f0edec] px-2 py-1 font-semibold">{rating === null ? noRating : `★ ${rating.toFixed(1)}`}</span>
              {tags.slice(0, 2).map((tag) => (
                <span key={tag} className="rounded-lg bg-[#fff1e2] px-2 py-1 font-semibold text-[#895100]">
                  {tag}
                </span>
              ))}
            </div>
            <div className="mt-4 space-y-2" aria-hidden="true">
              {[0, 1].map((i) => (
                <div key={i} className="flex items-center gap-2 rounded-xl bg-white p-2 shadow-sm">
                  <span className="h-1.5 flex-1 rounded-full bg-[#ebe7e7]" />
                  <span className="h-9 w-9 rounded-lg bg-[radial-gradient(circle_at_35%_35%,#fff3e2,#e9b98a)]" />
                </div>
              ))}
            </div>
          </div>
        </div>
      </div>
      <p className="mt-4 text-xs text-ink-subtle">{hint}</p>
    </aside>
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
        <img src={url} alt={label} className={wide ? "aspect-[16/7] w-full rounded-2xl object-cover" : "h-24 w-24 rounded-2xl border border-line object-contain"} />
      ) : (
        <p className={`flex items-center rounded-2xl border border-dashed border-line-strong bg-muted px-4 text-ink-muted ${wide ? "aspect-[16/7]" : "h-24"}`}>{emptyText}</p>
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

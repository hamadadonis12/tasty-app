import { ActionForm } from "@/components/action-form";
import { LimitedChoices } from "@/components/limited-choices";
import type { FormResult } from "@/lib/catalogue-actions";
import { Card, ErrorPanel, PageHeader } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import {
  removeBranchCover,
  removeRestaurantPicture,
  saveDistrict,
  saveListing,
  uploadBranchCover,
  uploadRestaurantPicture,
} from "@/lib/catalogue-actions";
import type { Profile, RestaurantPictures } from "@/lib/catalogue-types";
import { getT } from "@/lib/i18n/server";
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
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);
  const restaurant = restaurants.find((r) => r.branches.some((b) => b.id === branch.id)) ?? restaurants[0];

  let profile: Profile;
  let pictures: RestaurantPictures;

  try {
    [profile, pictures] = await Promise.all([
      api<Profile>(`/owner/restaurants/${restaurant.id}/profile`),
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
        <p className="mb-4 text-sm text-ink-muted">
          {t("pictures.note", {
            width: pictures.limits.cover.min_width,
            height: pictures.limits.cover.min_height,
            logo: pictures.limits.logo.min_width,
            size: Math.round(pictures.limits.max_kilobytes / 1024),
          })}
        </p>
        <div className="grid items-start gap-4 sm:grid-cols-[minmax(0,1fr)_10rem]">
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
          <details className="group mt-4 rounded-xl border border-line px-4">
            <summary className="flex min-h-12 cursor-pointer list-none items-center justify-between text-sm font-bold">
              {t("pictures.branchCovers")}
              <span aria-hidden="true" className="text-ink-subtle transition-transform group-open:rotate-90">›</span>
            </summary>
            <div className="grid gap-4 pb-4 sm:grid-cols-2">
            <p className="text-sm text-ink-muted sm:col-span-2">{t("pictures.branchNote")}</p>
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
          </details>
        )}
      </Card>

      <Card title={t("listing.howListed")}>
        <ActionForm action={saveListing} submitLabel={t("common.save")} className="space-y-4 text-sm">
          <input type="hidden" name="restaurant" value={restaurant.id} />
          <LimitedChoices name="cuisines" legend={t("listing.cuisines", { max: profile.limits.cuisines })} max={profile.limits.cuisines} options={profile.cuisines} />
          <LimitedChoices name="tags" tone="info" legend={t("listing.tags", { max: profile.limits.tags })} max={profile.limits.tags} options={profile.tags} />
        </ActionForm>
      </Card>

      <Card title={t("listing.districts")}>
        <p className="mb-3 text-sm text-ink-muted">{t("listing.districtsNote", { city: profile.city?.name ?? "" })}</p>
        <div className="grid gap-3 sm:grid-cols-2">
          {profile.branches.map((b) => (
            <ActionForm key={b.id} action={saveDistrict} submitLabel={t("common.save")} quiet>
              <input type="hidden" name="branch" value={b.id} />
              <label className="flex flex-col">
                <span className="text-sm font-semibold text-ink">{b.name}</span>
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
        ratingLine={profile.rating.average === null ? t("listing.noRatingYet") : t("listing.ratingLine", { average: profile.rating.average.toFixed(1), count: profile.rating.count })}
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
  ratingLine,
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
  ratingLine: string;
  hint: string;
}) {
  return (
    <aside aria-label={title} className="rounded-panel border bg-surface p-5 xl:sticky xl:top-[calc(var(--tl-topbar-height)+1.5rem)]">
      <h2 className="text-center text-sm font-semibold text-ink-muted">{title}</h2>
      <div className="mx-auto mt-3 w-[17rem] rounded-[2.5rem] border-[6px] border-[#1f1a14] bg-[#1f1a14] shadow-xl">
        <div className="overflow-hidden rounded-[1.8rem] bg-[#fcf9f8] text-[#1c1b1b]">
          <div
            aria-hidden="true"
            className="relative h-40 bg-[linear-gradient(135deg,#3a2410,#ff9930)] bg-cover bg-center"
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
      <p className="mt-4 text-sm font-semibold text-ink">{ratingLine}</p>
      <p className="mt-1 text-xs text-ink-subtle">{hint}</p>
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
      <p className="font-bold text-ink">{label}</p>
      {url ? (
        // eslint-disable-next-line @next/next/no-img-element
        <img src={url} alt={label} className={wide ? "aspect-[16/9] w-full rounded-2xl object-cover" : "aspect-square w-full rounded-2xl border border-line object-contain"} />
      ) : (
        <p className={`flex items-center justify-center rounded-2xl bg-[#F1E4D3] px-4 text-center text-[#7a6a58] dark:bg-white/5 dark:text-ink-muted ${wide ? "aspect-[16/9]" : "aspect-square text-xs"}`}>{emptyText}</p>
      )}
      <ActionForm action={upload} submitLabel={uploadLabel} quiet>
        {fields}
        <input
          type="file"
          name="image"
          accept="image/jpeg,image/png,image/webp"
          aria-label={label}
          className="w-full max-w-full text-xs text-ink-muted file:mr-2 file:min-h-9 file:cursor-pointer file:rounded-control file:border file:border-line-strong file:bg-surface file:px-3 file:text-sm file:font-bold file:text-ink"
        />
      </ActionForm>
      {url && (
        <ActionForm action={remove} submitLabel={removeLabel} quiet>
          {fields}
        </ActionForm>
      )}
    </div>
  );
}

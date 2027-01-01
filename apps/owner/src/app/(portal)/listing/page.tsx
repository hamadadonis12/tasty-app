import { ActionForm } from "@/components/action-form";
import { LimitedChoices } from "@/components/limited-choices";
import { DraftPictureInput, ListingDraftProvider, ListingPreview, StatusLookChoices, type PreviewData } from "@/components/listing-preview";
import type { FormResult } from "@/lib/catalogue-actions";
import { Card, ErrorPanel, PageHeader } from "@/components/ui";
import { ApiError, api, apiPage } from "@/lib/api";
import {
  removeBranchCover,
  removeRestaurantPicture,
  saveDistrict,
  saveListing,
  saveStatusLook,
  uploadBranchCover,
  uploadRestaurantPicture,
} from "@/lib/catalogue-actions";
import type { Profile, RestaurantPictures } from "@/lib/catalogue-types";
import { getT } from "@/lib/i18n/server";
import type { Offer } from "@/lib/portal-types";
import type { Menu } from "@/lib/types";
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

  // The branch whose page the preview draws: the chosen one, or the first.
  const previewBranch = branch.isAll ? restaurant.branches[0] : branch;
  const [menu, offers] = previewBranch
    ? await Promise.all([
        api<Menu>(`/owner/branches/${previewBranch.id}/menu`).catch(() => null),
        apiPage<Offer>(`/owner/branches/${previewBranch.id}/offers`).then((page) => page.items).catch(() => [] as Offer[]),
      ])
    : [null, [] as Offer[]];
  const sections = (menu?.categories ?? [])
    .map((c) => ({ name: c.name, items: c.items.filter((i) => i.availability !== "hidden") }))
    .filter((c) => c.items.length > 0);
  const branchCover = pictures.branches.find((b) => b.id === previewBranch?.id)?.cover_url ?? null;
  const live: PreviewData = {
    name: restaurant.name,
    cover: branchCover ?? pictures.cover_url,
    coverIsBranch: branchCover !== null,
    logo: pictures.logo_url,
    cuisines: profile.cuisines.filter((c) => c.selected).map((c) => c.name),
    district: profile.districts.find((d) => d.id === profile.branches.find((b) => b.id === previewBranch?.id)?.district_id)?.name ?? profile.city?.name ?? "",
    rating: profile.rating,
    offers: offers.filter((o) => o.live_now).map((o) => o.customer_text.headline),
    categories: sections.map((c) => c.name),
    section: sections[0] ? { name: sections[0].name, count: sections[0].items.length } : null,
    dishes: (sections[0]?.items ?? []).slice(0, 3).map((i) => ({
      id: i.id,
      name: i.name,
      description: i.description ?? null,
      price_centimes: i.effective_price_centimes,
      image: i.image_variants?.thumb ?? i.image_url ?? null,
    })),
    currency: menu?.branch?.currency ?? profile.currency,
    look: profile.status_look ?? { closed: "banner", busy: "banner" },
  };
  const saved = JSON.stringify([live.cover, live.logo, live.cuisines, live.look, profile.tags.filter((c) => c.selected).map((c) => c.code)]);

  return (
    <ListingDraftProvider saved={saved}>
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
        <div className="grid items-start gap-4 sm:grid-cols-[minmax(0,1fr)_13rem]">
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
            draftKind="cover"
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
            draftKind="logo"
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
          <LimitedChoices draft="cuisines" name="cuisines" legend={t("listing.cuisines", { max: profile.limits.cuisines })} max={profile.limits.cuisines} options={profile.cuisines} />
          <LimitedChoices draft="tags" name="tags" tone="info" legend={t("listing.tags", { max: profile.limits.tags })} max={profile.limits.tags} options={profile.tags} />
        </ActionForm>
      </Card>

      <Card title={t("listing.statusLook")}>
        <p className="mb-4 text-sm text-ink-muted">{t("listing.statusLookNote")}</p>
        <ActionForm action={saveStatusLook} submitLabel={t("common.save")} className="space-y-4 text-sm">
          <input type="hidden" name="restaurant" value={restaurant.id} />
          <StatusLookChoices saved={live.look} />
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

      <ListingPreview
        live={live}
        allCuisines={profile.cuisines.map((c) => ({ code: c.code, name: c.name }))}
        ratingLine={profile.rating.average === null ? t("listing.noRatingYet") : t("listing.ratingLine", { average: profile.rating.average.toFixed(1), count: profile.rating.count })}
      />
      </div>
    </ListingDraftProvider>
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
  draftKind = null,
}: {
  /** The restaurant's cover or logo: shown in the preview once chosen. */
  draftKind?: "cover" | "logo" | null;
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
        <DraftPictureInput kind={draftKind} label={label} className="w-full max-w-full text-xs text-ink-muted file:mr-2 file:min-h-9 file:cursor-pointer file:rounded-control file:border file:border-line-strong file:bg-surface file:px-3 file:text-sm file:font-bold file:text-ink" />
      </ActionForm>
      {url && (
        <ActionForm action={remove} submitLabel={removeLabel} quiet>
          {fields}
        </ActionForm>
      )}
    </div>
  );
}

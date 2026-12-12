import { ActionForm } from "@/components/action-form";
import { Card } from "@/components/ui";
import { removeBranchCover, removeRestaurantPicture, uploadBranchCover, uploadRestaurantPicture } from "@/lib/ad-actions";
import type { RestaurantPictures as Pictures } from "@/lib/ad-types";
import type { Translator } from "@/lib/i18n/translate";

const ACCEPT = "image/jpeg,image/png,image/webp";

/**
 * A restaurant's cover photo and logo, and each branch's own cover (owner
 * request, like HungerStation), as the customer app shows them: the logo
 * sits on the cover. Set here for a restaurant that sent its pictures by
 * email, or to take down one that should not be there. Without a cover the
 * app shows a food photo for the restaurant's cuisine.
 */
export function RestaurantPictures({ pictures, t }: { pictures: Pictures; t: Translator }) {
  const { limits } = pictures;

  return (
    <Card title={t("pictures.title")}>
      <div className="grid gap-4 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
        <div>
          <div className="relative aspect-video w-full overflow-hidden rounded-xl bg-black/5">
            {pictures.cover_url ? (
              // eslint-disable-next-line @next/next/no-img-element
              <img src={pictures.cover_url} alt={t("pictures.cover")} className="h-full w-full object-cover" />
            ) : (
              <p className="flex h-full items-center justify-center p-4 text-center text-sm text-black/60">{t("pictures.noCover")}</p>
            )}
            {pictures.logo_url && (
              // eslint-disable-next-line @next/next/no-img-element
              <img
                src={pictures.logo_url}
                alt={t("pictures.logo")}
                className="absolute bottom-3 left-3 h-14 w-14 rounded-xl border-2 border-white bg-white object-cover shadow"
              />
            )}
          </div>
          <p className="mt-2 text-xs text-black/60">{t("pictures.preview")}</p>
        </div>

        <div className="space-y-4">
          {(["cover", "logo"] as const).map((kind) => (
            <div key={kind} className="space-y-2">
              <p className="text-sm font-medium">{kind === "cover" ? t("pictures.cover") : t("pictures.logo")}</p>
              <p className="text-xs text-black/60">
                {t(kind === "cover" ? "pictures.coverHint" : "pictures.logoHint", {
                  width: limits[kind].min_width,
                  height: limits[kind].min_height,
                  size: Math.round(limits.max_kilobytes / 1024),
                })}
              </p>
              <ActionForm action={uploadRestaurantPicture} submitLabel={pictures[`${kind}_url`] ? t("pictures.replace") : t("pictures.upload")}>
                <input type="hidden" name="restaurant" value={pictures.id} />
                <input type="hidden" name="kind" value={kind} />
                <input type="file" name="image" accept={ACCEPT} required aria-label={kind === "cover" ? t("pictures.cover") : t("pictures.logo")} className="text-sm" />
              </ActionForm>
              {pictures[`${kind}_url`] && (
                <ActionForm action={removeRestaurantPicture} submitLabel={t("pictures.remove")} tone="quiet">
                  <input type="hidden" name="restaurant" value={pictures.id} />
                  <input type="hidden" name="kind" value={kind} />
                </ActionForm>
              )}
            </div>
          ))}
        </div>
      </div>

      {pictures.branches.length > 1 && (
        <div className="mt-6 space-y-3">
          <p className="text-sm font-medium">{t("pictures.branchCovers")}</p>
          <p className="text-xs text-black/60">{t("pictures.branchCoversHint")}</p>
          <ul className="space-y-3">
            {pictures.branches.map((branch) => (
              <li key={branch.id} className="flex flex-wrap items-center gap-3 border-t border-black/10 pt-3">
                {branch.cover_url ? (
                  // eslint-disable-next-line @next/next/no-img-element
                  <img src={branch.cover_url} alt="" className="aspect-video w-28 rounded-lg object-cover" />
                ) : (
                  <span className="flex aspect-video w-28 items-center justify-center rounded-lg bg-black/5 text-center text-[11px] text-black/55">
                    {t("pictures.usesRestaurantCover")}
                  </span>
                )}
                <span className="min-w-32 font-medium">{branch.name}</span>
                <ActionForm action={uploadBranchCover} submitLabel={branch.cover_url ? t("pictures.replace") : t("pictures.upload")}>
                  <input type="hidden" name="restaurant" value={pictures.id} />
                  <input type="hidden" name="branch" value={branch.id} />
                  <input type="file" name="image" accept={ACCEPT} required aria-label={t("pictures.branchCoverOf", { branch: branch.name })} className="text-sm" />
                </ActionForm>
                {branch.cover_url && (
                  <ActionForm action={removeBranchCover} submitLabel={t("pictures.remove")} tone="quiet">
                    <input type="hidden" name="restaurant" value={pictures.id} />
                    <input type="hidden" name="branch" value={branch.id} />
                  </ActionForm>
                )}
              </li>
            ))}
          </ul>
        </div>
      )}
    </Card>
  );
}

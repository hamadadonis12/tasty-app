import { shortDateTime } from "@/lib/format";
import type { Locale } from "@/lib/format";
import type { Translator } from "@/lib/i18n/translate";
import type { DisputePhoto } from "@/lib/operations-types";

/**
 * The photos a customer sent with a problem report (plan S2).
 *
 * Each one loads through the console's own route, which fetches it with the
 * administrator's session: the API checks the permission and records the
 * view. A photo deleted after the retention period says so instead.
 */
export function DisputePhotos({
  disputeId,
  photos,
  t,
  locale,
}: {
  disputeId: string;
  photos: DisputePhoto[];
  t: Translator;
  locale: Locale;
}) {
  return (
    <div className="space-y-2 text-sm">
      <div className="flex flex-wrap gap-3">
        {photos.map((photo, i) =>
          photo.removed_at ? (
            <p key={photo.id} className="text-black/60">
              {t("ops.disputePhotoRemoved", { number: i + 1, when: shortDateTime(photo.removed_at, locale) })}
            </p>
          ) : (
            <a key={photo.id} href={`/dispute-photo/${disputeId}/${photo.id}`} target="_blank" rel="noreferrer noopener">
              {/* eslint-disable-next-line @next/next/no-img-element -- a private, audited photo: not for the image optimiser */}
              <img
                src={`/dispute-photo/${disputeId}/${photo.id}`}
                alt={t("ops.disputePhotoAlt", { number: i + 1 })}
                className="max-h-64 rounded-xl border border-black/10 object-contain"
                referrerPolicy="no-referrer"
              />
            </a>
          ),
        )}
      </div>
      <p className="text-xs text-black/60">{t("ops.disputePhotosViewRecorded")}</p>
    </div>
  );
}

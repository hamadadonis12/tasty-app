import { Pill } from "./ui";
import { shortDateTime } from "@/lib/format";
import type { Locale } from "@/lib/format";
import type { Translator } from "@/lib/i18n/translate";
import type { DeliveryProof as Proof } from "@/lib/types";

/**
 * The driver's photo of the hand-over (feature #41).
 *
 * The link comes from the API already signed and works for a few minutes
 * only, so it is shown, never stored or copied into another page. A photo
 * removed after the retention period says so instead.
 */
export function DeliveryProof({ proof, t, locale }: { proof: Proof | null | undefined; t: Translator; locale: Locale }) {
  if (!proof) {
    return <p className="text-sm text-black/60">{t("proof.none")}</p>;
  }

  return (
    <div className="space-y-2 text-sm">
      <p className="flex flex-wrap items-center gap-2">
        {proof.left_at_door && <Pill tone="warn">{t("proof.leftAtDoor")}</Pill>}
        {proof.taken_at && <span className="text-black/70">{t("proof.takenAt", { when: shortDateTime(proof.taken_at, locale) })}</span>}
      </p>
      {proof.photo_url ? (
        <>
          {/* eslint-disable-next-line @next/next/no-img-element -- a signed, private, short-lived link: not for the image optimiser */}
          <img
            src={proof.photo_url}
            alt={t("proof.alt")}
            className="max-h-80 rounded-xl border border-black/10 object-contain"
            referrerPolicy="no-referrer"
          />
          <p className="text-xs text-black/60">{t("proof.linkExpires", { when: shortDateTime(proof.photo_expires_at, locale) })}</p>
        </>
      ) : (
        <p className="text-black/60">
          {proof.removed_at ? t("proof.removed", { when: shortDateTime(proof.removed_at, locale) }) : t("proof.noPhoto")}
        </p>
      )}
    </div>
  );
}

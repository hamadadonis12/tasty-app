import { Pill } from "./ui";
import { shortDateTime } from "@/lib/format";
import type { Locale } from "@/lib/format";
import type { Translator } from "@/lib/i18n/translate";
import type { DeliveryProof as Proof } from "@/lib/types";

/**
 * The driver's photo of the hand-over (feature #41).
 *
 * Loaded through the console's own route, which fetches it with the
 * administrator's session: the API checks the permission and records the
 * view. A photo removed after the retention period says so instead.
 */
export function DeliveryProof({
  deliveryId,
  proof,
  t,
  locale,
}: {
  deliveryId: string;
  proof: Proof | null | undefined;
  t: Translator;
  locale: Locale;
}) {
  if (!proof) {
    return <p className="text-sm text-black/60">{t("proof.none")}</p>;
  }

  return (
    <div className="space-y-2 text-sm">
      <p className="flex flex-wrap items-center gap-2">
        {proof.left_at_door && <Pill tone="warn">{t("proof.leftAtDoor")}</Pill>}
        {proof.taken_at && <span className="text-black/70">{t("proof.takenAt", { when: shortDateTime(proof.taken_at, locale) })}</span>}
      </p>
      {proof.has_photo ? (
        <>
          {/* eslint-disable-next-line @next/next/no-img-element -- a private, audited photo: not for the image optimiser */}
          <img
            src={`/delivery-proof/${deliveryId}`}
            alt={t("proof.alt")}
            className="max-h-80 rounded-xl border border-black/10 object-contain"
            referrerPolicy="no-referrer"
          />
          <p className="text-xs text-black/60">{t("proof.viewRecorded")}</p>
        </>
      ) : (
        <p className="text-black/60">
          {proof.removed_at ? t("proof.removed", { when: shortDateTime(proof.removed_at, locale) }) : t("proof.noPhoto")}
        </p>
      )}
    </div>
  );
}

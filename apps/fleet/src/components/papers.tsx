import { shortDate } from "@/lib/format";
import type { Translate } from "@/lib/i18n/messages";
import type { DriverProfile } from "@/lib/types";
import { Pill } from "./kit";

/** A paper's state as the design shows it: OK until a date, ends soon, expired, or a renewal sent. */
export function PaperPill({ paper, t, locale, tz }: { paper: DriverProfile["papers"][number]; t: Translate; locale: string; tz: string }) {
  if (paper.renewal_pending) return <Pill tone="blue">{t("drivers.renewalSent")}</Pill>;
  if (paper.days_left === null) return <Pill tone="green">{t("drivers.papers.ok")}</Pill>;
  if (paper.days_left < 0) return <Pill tone="red">{t("drivers.papers.expired")}</Pill>;
  const until = paper.expires_on ? shortDate(paper.expires_on, locale, tz) : "";
  if (paper.days_left <= 30) return <Pill tone="amber">{t("drivers.endsOn", { date: until, count: paper.days_left })}</Pill>;
  return <Pill tone="green">{t("drivers.okUntil", { date: until })}</Pill>;
}

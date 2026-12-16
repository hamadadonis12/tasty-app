import { ViewTabs } from "@/components/page";
import type { Translator } from "@/lib/i18n/translate";

/** TastyLife Plus's plans and members, as two tabs of one page. */
export function PlusTabs({ t, current }: { t: Translator; current: "plans" | "members" }) {
  return (
    <ViewTabs
      label={t("plus.title")}
      items={[
        { href: "/plus", label: t("plus.plans"), current: current === "plans" },
        { href: "/plus/members", label: t("plus.members"), current: current === "members" },
      ]}
    />
  );
}

import type { AdBanner } from "./ad-types";
import type { Translator } from "./i18n/translate";

/** How the console describes a banner in words. */

/** "Burger Lab", "Lab Classic at Burger Lab", "Code BURGER10"... */
export function targetText(banner: AdBanner, t: Translator): string {
  const target = banner.target;
  switch (target.type) {
    case "restaurant":
      return target.restaurant_name ?? "—";
    case "dish":
      return t("ads.dishAt", { dish: target.item_name ?? "—", restaurant: target.restaurant_name ?? "—" });
    case "cuisine":
      return `${target.label}: ${target.cuisine ?? "—"}`;
    case "promo_code":
      return t("ads.codeText", { code: target.promo_code ?? "—" });
    default:
      return `${target.label}: ${target.app_path ?? "—"}`;
  }
}

/** Everywhere, or the cities and zones it is limited to. */
export function whereText(banner: AdBanner, t: Translator): string {
  const places = [...banner.cities.map((c) => c.name), ...banner.zones.map((z) => z.name)];
  return places.length === 0 ? t("ads.everywhere") : places.join(", ");
}

export function bannerState(banner: AdBanner, t: Translator): { tone: "good" | "warn" | "neutral"; label: string } {
  if (!banner.active) return { tone: "warn", label: t("ads.paused") };
  if (banner.running) return { tone: "good", label: t("ads.running") };
  return { tone: "neutral", label: new Date(banner.starts_at) > new Date() ? t("ads.scheduled") : t("ads.ended") };
}

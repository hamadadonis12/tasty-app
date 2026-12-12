import type { MessageKey } from "./i18n/messages";

/**
 * Promoted banners ("ads") and restaurant pictures, as the API sends them
 * (owner request, like HungerStation).
 */

export const PLACEMENTS = ["home_carousel", "picked_for_you"] as const;
export const TARGET_TYPES = ["restaurant", "dish", "cuisine", "promo_code", "app_link"] as const;

export type Placement = (typeof PLACEMENTS)[number];
export type TargetType = (typeof TARGET_TYPES)[number];

/** One stored size of a picture, as JPEG and WebP. */
export type PictureSize = { width: number; height: number; jpeg: string | null; webp: string | null };

export type PictureLimits = { ratio: number; min_width: number; min_height: number; widths: number[] };

export type RestaurantPictures = {
  id: string;
  cover_url: string | null;
  cover_sizes: PictureSize[];
  logo_url: string | null;
  logo_sizes: PictureSize[];
  branches: { id: string; name: string; cover_url: string | null; cover_sizes: PictureSize[] }[];
  limits: { cover: PictureLimits; logo: PictureLimits; max_kilobytes: number };
};

export type AdBanner = {
  id: string;
  title: string;
  placement: Placement;
  placement_label: string;
  image_url: string | null;
  image_sizes: PictureSize[];
  target: {
    type: TargetType;
    label: string;
    restaurant_id: string | null;
    restaurant_name: string | null;
    item_id: string | null;
    item_name: string | null;
    cuisine: string | null;
    promo_code: string | null;
    app_path: string | null;
  };
  cities: { id: string; name: string }[];
  zones: { id: string; name: string }[];
  starts_at: string;
  ends_at: string | null;
  position: number;
  active: boolean;
  /** Switched on and inside its dates right now. */
  running: boolean;
  stats: { impressions: number; taps: number; tap_rate_percent: number | null };
  created_at: string | null;
  updated_at: string | null;
  /** Only on one banner's page: the last 30 days. */
  daily?: { day: string; impressions: number; taps: number }[];
};

/** The lists the list endpoint sends with the banners. */
export type AdMeta = {
  placements: { value: Placement; label: string }[];
  target_types: { value: TargetType; label: string }[];
  app_paths: string[];
  image: PictureLimits;
};

/** The app's screens a banner may open, by name. */
export const SCREEN_NAMES: Record<string, MessageKey> = {
  "/rewards": "ads.screenRewards",
  "/orders": "ads.screenOrders",
  "/favourites": "ads.screenFavourites",
  "/search": "ads.screenSearch",
  "/explore": "ads.screenExplore",
  "/help": "ads.screenHelp",
};

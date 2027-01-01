/**
 * Shapes for the restaurant's listing, menu extras and money pages
 * (audits G-111, G-125, G-110, G-123). The API builds these with presenter
 * classes its OpenAPI document describes only as "an object", so they are
 * written out here from apps/api/app/Http/Api/V1/Owner and Resources.
 */

export type ListEntry = { code: string; name: string; selected: boolean };

export type Profile = {
  id: string;
  city: { name: string; currency: string } | null;
  currency: string;
  limits: { cuisines: number; tags: number };
  cuisines: ListEntry[];
  tags: ListEntry[];
  districts: { id: string; name: string }[];
  branches: { id: string; name: string; district_id: string | null; currency: string }[];
  rating: { average: number | null; count: number };
  /** How the customer app shows the restaurant while closed or busy (owner request). */
  status_look?: StatusLook;
};

export type StatusLook = { closed: "banner" | "greyed"; busy: "banner" | "badge" };

/** One stored size of a picture, as JPEG and WebP. */
export type PictureSize = { width: number; height: number; jpeg: string | null; webp: string | null };

/** The shape rules the API applies, to say them before an upload. */
export type PictureLimits = { ratio: number; min_width: number; min_height: number; widths: number[] };

/** The restaurant's cover and logo, and each branch's own cover (owner request). */
export type RestaurantPictures = {
  id: string;
  cover_url: string | null;
  cover_sizes: PictureSize[];
  logo_url: string | null;
  logo_sizes: PictureSize[];
  branches: { id: string; name: string; cover_url: string | null; cover_sizes: PictureSize[] }[];
  limits: { cover: PictureLimits; logo: PictureLimits; max_kilobytes: number };
};

export type Review = {
  id: string;
  order_reference: string | null;
  branch: string | null;
  score: number;
  comment: string | null;
  created_at: string;
};

export type ServingTime = { weekday: number; starts_at: string; ends_at: string };

export type Mark = { code: string; label: string };

/** A dish with the details this page edits (from GET owner/branches/{b}/menu). */
export type MenuDish = {
  id: string;
  name: string;
  /** The menu price, for the combo form's "bought separately" total. */
  price_centimes?: number;
  allergens: Mark[];
  dietary: Mark[];
  photos: { id: string; url: string | null }[];
  own_serving_times: ServingTime[];
};

export type MenuCategory = {
  id: string;
  name: string;
  serving_times: ServingTime[];
  items: MenuDish[];
};

export type Combo = {
  id: string;
  name: string;
  description: string | null;
  price_centimes: number;
  /** The dishes bought one by one, and what the combo saves (staging report, S4). */
  separate_price_centimes?: number;
  saving_centimes?: number;
  active: boolean;
  position: number;
  items: { item_id: string | null; name: string | null; quantity: number }[];
};

export type Statement = {
  id: string;
  number: string;
  currency: string;
  period_start: string;
  period_end: string;
  line_count: number;
  gross_minor: number;
  commission_minor: number;
  adjustments_minor: number;
  /** Cash the restaurant already took at the counter (cash pickups, review F1). */
  cash_held_minor?: number;
  /** Negative: the restaurant owes TastyLife the difference. */
  net_minor: number;
  balance?: "payable_to_party" | "owed_by_party" | "nothing_due";
  /** carried_forward: what you owed is taken off your next statement (PR #50 review 4). */
  status: "issued" | "paid" | "carried_forward";
  paid_at: string | null;
  payment_reference: string | null;
  /** Orders on this statement from before its period, not on any earlier statement (QA S1). */
  earlier?: { line_count: number; gross_minor: number; earliest_at: string } | null;
};

export type CommissionRule = {
  id: string;
  percent_bps: number;
  fixed_minor: number;
  currency: string;
  effective_from: string;
  effective_to: string | null;
  note: string | null;
};

export type Dispute = {
  id: string;
  order_id: string | null;
  order_reference: string | null;
  opened_by_party: "customer" | "restaurant";
  reason: string | null;
  description: string | null;
  status: "open" | "investigating" | "resolved" | "rejected";
  resolution_code: string | null;
  resolution_amount_minor: number | null;
  currency: string;
  created_at: string;
};

/** The codes a dish can be marked with; the API words them. */
export const ALLERGENS = [
  "gluten", "crustaceans", "eggs", "fish", "peanuts", "soy", "milk",
  "tree_nuts", "celery", "mustard", "sesame", "sulphites", "lupin", "molluscs",
] as const;

export const DIETARY = ["vegetarian", "vegan", "halal", "gluten_free", "spicy", "contains_pork", "contains_alcohol"] as const;

export const RESTAURANT_DISPUTE_REASONS = [
  "commission_incorrect", "order_not_settled", "customer_claim_unfair", "missing_items", "other",
] as const;

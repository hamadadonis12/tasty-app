/**
 * Shapes for the restaurant portal's advanced pages (offers, reviews, the
 * menu table, the richer sales report). Written by hand from the API's
 * presenters (RestaurantOfferPresenter, Owner\ReviewController,
 * MenuBulkController, Owner\ReportController): the generated document types
 * these arrays loosely, as "array of anything".
 */
import type { Report } from "./types";

export const OFFER_KINDS = ["percent", "fixed", "free_delivery", "buy_x_get_y"] as const;
export type OfferKind = (typeof OFFER_KINDS)[number];

export const OFFER_SCOPES = ["menu", "categories", "items"] as const;
export type OfferScope = (typeof OFFER_SCOPES)[number];

export type OfferState = "scheduled" | "active" | "paused" | "stopped" | "expired";

/** A happy hour: ISO weekdays (1 = Monday), "HH:MM" to "HH:MM" on the branch clock. */
export type OfferSlot = { days: number[]; from: string; to: string };

export type CustomerText = { headline: string; conditions: string[] };

export type Offer = {
  id: string;
  name: string;
  kind: OfferKind;
  percent_bps: number;
  amount_minor: number;
  max_discount_minor: number | null;
  buy_quantity: number;
  get_quantity: number;
  currency: string;
  scope: OfferScope;
  targets: { id: string; name: string }[];
  /** Null: every branch of the restaurant. */
  branch: { id: string; name: string } | null;
  min_subtotal_minor: number;
  schedule: OfferSlot[];
  starts_at: string;
  ends_at: string | null;
  max_uses_total: number | null;
  max_uses_per_customer: number | null;
  uses_count: number;
  state: OfferState;
  state_label: string | null;
  review_status: "approved" | "pending" | "rejected";
  review_note: string | null;
  /** Whether a customer ordering now would get it. */
  live_now: boolean;
  customer_text: CustomerText;
  created_at: string | null;
};

export type OffersMeta = { require_approval: boolean; whole_restaurant_allowed: boolean };

export const REPORT_REASONS = ["abusive", "personal_information", "not_about_order", "spam", "other"] as const;
export type ReportReason = (typeof REPORT_REASONS)[number];

export type Review = {
  id: string;
  order_reference: string | null;
  /** "Marie K." Absent from older API builds. */
  customer?: string | null;
  branch: string | null;
  score: number;
  comment: string | null;
  created_at: string | null;
  reply: string | null;
  replied_at: string | null;
  reported: boolean;
  report_reason: string | null;
};

export type ReviewsMeta = {
  summary: { average: number | null; count: number; unanswered: number; by_score: Record<string, number> };
  report_reasons: string[];
  reply_max_length: number;
  read_only: boolean;
  current_page?: number;
  last_page?: number;
  total?: number;
};

export type Availability = "available" | "out_of_stock_until_open" | "hidden";

/** One row of the check the API makes before saving the menu table or a spreadsheet. */
export type BulkRow = {
  row: number;
  id: string | null;
  name: string;
  action: "update" | "create" | "unchanged" | "error";
  /** field => [before, after] */
  changes: Record<string, [unknown, unknown]>;
  errors: string[];
};

export type BulkResult = {
  dry_run: boolean;
  valid: boolean;
  saved: number;
  summary: { update: number; create: number; unchanged: number; problems: number };
  rows: BulkRow[];
};

/** One table edit sent to the API. */
export type BulkEdit = { id: string; price_centimes?: number; availability?: Availability; category_id?: string };

export type Headline = {
  orders_placed: number;
  orders_delivered: number;
  orders_cancelled: number;
  revenue_centimes: number;
  average_order_centimes: number;
  average_rating: number | null;
  ratings: number;
};

/** The sales report with the figures added for the portal's "Sales reports" page. Older API builds lack them. */
export type FullReport = Report & {
  currency?: string;
  best_dishes?: { name: string; quantity: number; revenue_centimes: number; currency: string }[];
  /** day 1 = Monday, hour 0-23, on the branch clock. */
  busy_hours?: { day: number; hour: number; orders: number }[];
  ratings_trend?: { week_of: string; ratings: number; average: number | null }[];
  current?: Headline;
  previous?: Headline & { from: string; to: string };
};

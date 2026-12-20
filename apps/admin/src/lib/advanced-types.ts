import type { MoreLanguageFields } from "@/lib/more-languages";
import type { ResponseData } from "@tastylife/types";

/**
 * Shapes for the close-out admin tools: marketing, the live operations map,
 * live support chat, vouchers and the finance overview.
 *
 * Taken from the generated API types where the API document describes the
 * answer; written here for paginated lists, which the document describes
 * only as "an object".
 */

// --- Live operations map ---------------------------------------------------

// The API document cannot read this answer's shape (it is built in a
// separate class), so it is written here from LiveOperationsBoard.

export type LiveOrder = {
  delivery_id: string;
  order_id: string | null;
  order_reference: string | null;
  stage: string;
  stage_group: "waiting" | "to_restaurant" | "to_customer" | "other";
  restaurant: string | null;
  branch: { name: string; lat: number | null; lng: number | null } | null;
  dropoff: { area: string | null; lat: number | null; lng: number | null };
  driver: { id: string; name: string | null; vehicle_type: string | null } | null;
  placed_at: string | null;
  dropoff_eta_at: string | null;
  updated_at: string | null;
  late: boolean;
  late_reason: "past_arrival_window" | "no_driver" | "stuck" | null;
  minutes_late: number;
  can_reassign: boolean;
  can_offer_to_driver: boolean;
};

export type LiveDriver = {
  driver_id: string;
  name: string | null;
  vehicle_type: string | null;
  live_deliveries: number;
  location: { lat: number; lng: number; recorded_at: string; age_seconds: number; is_fresh: boolean } | null;
};

export type LiveOperations = {
  generated_at: string;
  counts: { active: number; late: number; waiting_for_driver: number; online_drivers: number; free_drivers: number };
  orders: LiveOrder[];
  truncated: boolean;
  drivers: LiveDriver[] | null;
  driver_positions_hidden: boolean;
  no_driver_after_minutes: number;
};

// --- Marketing ---------------------------------------------------------------

export type SegmentRules = {
  city_ids?: string[];
  zone_ids?: string[];
  last_order_after?: string;
  last_order_before?: string;
  min_orders?: number;
  max_orders?: number;
  spend_min?: number;
  spend_max?: number;
  spend_currency?: "CDF" | "USD";
  cuisine_ids?: string[];
  languages?: string[];
  platforms?: string[];
  never_ordered?: boolean;
  lapsed_days?: number;
  tiers?: string[];
};

export type Segment = { id: string; name: string; rules: SegmentRules; updated_at: string | null };

export type AudienceCount = { people: number; with_app: number; push_configured?: boolean };

export type CampaignResults = {
  targeted: number;
  sent: number;
  waiting: number;
  capped: number;
  skipped: number;
  delivered: number;
  opened: number;
  ordered_24h?: number;
  orders_24h?: number;
  order_totals_24h?: Record<string, number>;
};

export type CampaignStatus = "draft" | "scheduled" | "running" | "paused" | "completed" | "cancelled";

export type Campaign = {
  id: string;
  name: string;
  type: "one_off" | "recurring" | "automated";
  trigger: "abandoned_bag" | "first_order" | "win_back" | "birthday" | null;
  trigger_delay: number | null;
  status: CampaignStatus;
  segment: { id: string; name: string } | null;
  channels: { push: boolean; inbox: boolean; sms: boolean };
  image_url: string | null;
  deep_link: { type: string; target: string | null } | null;
  send_at: string | null;
  recurrence: "daily" | "weekly" | null;
  recurrence_ends_at: string | null;
  next_run_at: string | null;
  respect_quiet_hours: boolean;
  quiet_start: number;
  quiet_end: number;
  frequency_cap: number;
  launched_at: string | null;
  created_at: string | null;
  totals?: CampaignResults;
};

export type CampaignVariant = MoreLanguageFields<"title" | "body"> & {
  code: "A" | "B" | "C";
  split_percent: number;
  title_en: string;
  body_en: string;
  title_fr: string;
  body_fr: string;
  results?: CampaignResults;
};

export type CampaignDetail = Campaign & {
  variants: CampaignVariant[];
  results: CampaignResults;
  runs: { id: string; status: string; audience: number; started_at: string | null; finished_at: string | null }[];
};

export type TestRecipient = { id: number; name: string | null; added_at: string };

export type Option = { id: string; name: string };

// --- Support chat ------------------------------------------------------------

export type ChatTimers = {
  first_response_due_at: string;
  first_responded_at: string | null;
  first_response_missed: boolean;
  waiting_since: string | null;
  reply_due_at: string | null;
  reply_overdue: boolean;
  waiting_seconds: number;
};

export type ChatSummary = {
  id: string;
  reference: string;
  status: "waiting" | "active" | "closed";
  topic: string | null;
  language: string;
  customer_name: string | null;
  order: { id: string; reference: string } | null;
  assigned_to: { id: number; name: string | null } | null;
  assigned_to_me: boolean;
  outcome: string | null;
  opened_at: string | null;
  closed_at: string | null;
  timers: ChatTimers;
  last_message?: { author: string; body: string; at: string | null } | null;
};

export type ChatOrder = {
  id: string;
  reference: string;
  status: string;
  restaurant: string | null;
  total_minor: number;
  currency: string;
  placed_at: string | null;
  refundable: boolean;
  paid_online_minor: number;
};

export type ChatDetail = ChatSummary & {
  outcome_note: string | null;
  messages: { id: string; author: "customer" | "agent" | "system"; author_name: string | null; body: string; at: string | null }[];
  customer: { customer_id: string; name: string | null; language: string | null; orders: ChatOrder[] } | null;
  /** Whether a reply also reaches the customer's phone as a notification (staging report, S19). */
  customer_gets_push?: boolean;
  outcomes: string[];
};

export type CannedReply = MoreLanguageFields<"body"> & { id: string; title: string; body_en: string; body_fr: string; active: boolean };

// --- Vouchers ----------------------------------------------------------------

export type VoucherPerformance = {
  codes: number;
  codes_used: number;
  uses: number;
  released: number;
  customers: number;
  given: { currency: string; discount_minor: number; restaurant_minor: number; tastylife_minor: number }[];
};

export type Voucher = {
  id: string;
  code: string;
  kind: "percent" | "fixed";
  percent_bps: number;
  amount_minor: number;
  currency: string;
  min_subtotal_minor: number;
  max_discount_minor: number | null;
  starts_at: string | null;
  ends_at: string | null;
  max_uses_total: number | null;
  max_uses_per_customer: number;
  uses_count: number;
  first_order_only: boolean;
  max_previous_orders: number | null;
  lapsed_days: number | null;
  budget_minor: number | null;
  spent_minor: number;
  budget_left_minor: number | null;
  funded_by: "platform" | "restaurant" | "shared";
  restaurant_share_bps: number;
  restaurant: string | null;
  city: string | null;
  active: boolean;
  /** Shown to every customer in the app (moved here from Growth, staging report S21). */
  advertised?: boolean;
  /** Given to this one customer only. */
  customer?: { id: string; name: string | null } | null;
  performance?: VoucherPerformance;
};

export type VoucherBatch = {
  id: string;
  name: string;
  prefix: string;
  quantity: number;
  active_codes: number;
  created_at: string | null;
  rules: Voucher | null;
  performance: VoucherPerformance;
};

// --- Finance overview --------------------------------------------------------

/**
 * The document describes everything but the driver cash totals, which it
 * reads as a string (they are built from a grouped collection); corrected
 * here from FinanceOverview::driverCash in the API.
 */
export type FinanceOverview = Omit<ResponseData<"admin.finance.overview">, "driver_cash"> & {
  driver_cash: {
    totals: { currency: string; drivers: number; held_minor: number }[];
    drivers: { driver_id: string | null; name: string | null; currency: string; held_minor: number; last_hand_in_at: string | null }[];
    truncated: boolean;
  };
};

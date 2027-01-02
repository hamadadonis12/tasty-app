import type { MoreLanguageFields } from "@/lib/more-languages";

/**
 * Shapes for cities, catalogue, money, disputes, growth and support
 * (audits G-117, G-111, G-122, G-110, G-123, G-127, G-129).
 *
 * The API's OpenAPI document describes most of these answers only as "an
 * object" (they are built by presenter classes), so they are written out here
 * from the presenters in apps/api/app/Http/Api/V1/Resources.
 */

export type MoneyMinor = number;

export type City = {
  id: string;
  code: string;
  name: string;
  country_code: string;
  timezone: string;
  currency: string;
  support: { phone: string | null; email: string | null; whatsapp: string | null };
  active: boolean;
  is_default: boolean;
  districts: { id: string; code: string; name: string; active: boolean }[];
  zones: { id: string; name: string; active: boolean }[];
  restaurants: number;
  drivers: number;
  /** Proof-of-delivery photo before the code (#41): null follows the platform. */
  proof_photo_required?: boolean | null;
  proof_photo_required_by_platform?: boolean;
  /** Driver cash limit (B2), minor units in the city's currency: null follows the platform. */
  cash_limit_minor?: number | null;
  cash_warning_minor?: number | null;
  cash_hand_in_note?: string | null;
  /** What applies: the city's own limit or the platform's; nulls when there is none. */
  cash_limit_in_force?: { currency: string; limit_minor: number | null; warning_minor: number | null; limit_from_city: boolean };
};

/** A driver over their city's cash limit, or above the warning (B2). */
export type DriverOverCashLimit = {
  driver_id: string | null;
  name: string | null;
  level: "over" | "warning";
  currency: string;
  held_minor: number;
  limit_minor: number | null;
  warning_minor: number | null;
  over_by_minor: number;
  to_hand_in_minor: number;
  last_hand_in_at: string | null;
};

export type ExchangeRates = {
  currencies: string[];
  current: { base_currency: string; quote_currency: string; rate: string | null }[];
  history: {
    id: string;
    base_currency: string;
    quote_currency: string;
    rate: string;
    effective_at: string;
    entered_by: string | null;
    note: string | null;
  }[];
};

export type CatalogueEntry = MoreLanguageFields<"name"> & {
  id: string;
  code: string;
  name_en: string;
  name_fr: string;
  active: boolean;
  position: number;
  restaurants: number;
};

export type Rating = {
  id: string;
  order_reference: string | null;
  restaurant: string | null;
  driver: string | null;
  restaurant_score: number;
  driver_score: number | null;
  comment: string | null;
  status: "published" | "hidden";
  moderation_code: string | null;
  moderated_by: string | null;
  created_at: string;
};

export type Statement = {
  id: string;
  number: string;
  party_type: "restaurant" | "driver";
  party_id: string | null;
  party_name: string | null;
  currency: string;
  period_start: string;
  period_end: string;
  line_count: number;
  gross_minor: MoneyMinor;
  commission_minor: MoneyMinor;
  adjustments_minor: MoneyMinor;
  /** Cash the party already took from customers, set against the net (review F1, F4). */
  cash_held_minor?: MoneyMinor;
  /** Negative: the party owes TastyLife the difference. */
  net_minor: MoneyMinor;
  balance?: "payable_to_party" | "owed_by_party" | "nothing_due";
  /** carried_forward: negative, taken off the party's next statement (PR #50 review 4). */
  status: "issued" | "paid" | "carried_forward";
  paid_at: string | null;
  payment_reference: string | null;
  /** Where a driver's pay goes, masked ("M-Pesa ••• 4521"); null for a restaurant (G-121). */
  payout_destination?: string | null;
  /**
   * Orders (a driver's trips) on this statement from before its period,
   * settled now because no earlier statement had them (QA S1); null when
   * everything is from the period.
   */
  earlier?: { line_count: number; gross_minor: MoneyMinor; earliest_at: string } | null;
  created_at: string;
  lines?: {
    kind: "order" | "delivery" | "tip" | "adjustment" | "cash";
    /** From before the statement's period (QA S1). */
    before_period?: boolean;
    reference: string;
    occurred_at: string;
    gross_minor: MoneyMinor;
    commission_minor: MoneyMinor;
    adjustment_minor: MoneyMinor;
    cash_held_minor?: MoneyMinor;
    net_minor: MoneyMinor;
  }[];
};

/** The cash a driver holds for TastyLife, and its history (review F4). */
export type DriverCash = {
  driver_id: string;
  held: { currency: string; held_minor: MoneyMinor }[];
  entries: {
    id: string;
    kind: "collected" | "handed_in" | "deducted";
    amount_minor: MoneyMinor;
    currency: string;
    order_reference: string | null;
    statement_number: string | null;
    note: string | null;
    recorded_by: string | null;
    occurred_at: string | null;
  }[];
};

/** A payment whose money has to go back (review F11). */
export type PaymentOwedBack = {
  id: string;
  order_id: string | null;
  order_reference: string | null;
  provider: string;
  status: string;
  amount_minor: MoneyMinor;
  currency: string;
  late_succeeded_at: string | null;
  refund_required_at: string | null;
  refund_requested_at: string | null;
  refund_failure_reason: string | null;
  refunded_at: string | null;
};

export type Adjustment = {
  id: string;
  party_type: "restaurant" | "driver";
  party_name: string | null;
  amount_minor: MoneyMinor;
  currency: string;
  reason_code: string;
  note: string | null;
  statement_number: string | null;
  created_by: string | null;
  created_at: string;
};

export type ReconciliationReport = {
  id: string;
  city: string | null;
  business_date: string;
  totals: Record<
    string,
    {
      orders_delivered: number;
      delivered_total_minor: MoneyMinor;
      payments_recorded_minor: MoneyMinor;
      cash_collected_minor: MoneyMinor;
      settled_gross_minor: MoneyMinor;
    }
  >;
  orders_checked: number;
  mismatch_count: number;
  generated_at: string;
  mismatches?: {
    code: string;
    order_id: string | null;
    order_reference: string | null;
    restaurant: string | null;
    currency: string;
    expected_minor: MoneyMinor | null;
    actual_minor: MoneyMinor | null;
  }[];
};

export type Dispute = {
  id: string;
  order_id: string | null;
  order_reference: string | null;
  restaurant: string | null;
  opened_by_party: "customer" | "restaurant";
  reason_code: string;
  reason: string | null;
  description: string | null;
  status: "open" | "investigating" | "resolved" | "rejected";
  assigned_to: string | null;
  resolution_code: string | null;
  resolution_amount_minor: MoneyMinor | null;
  currency: string;
  order_total_minor: MoneyMinor | null;
  created_at: string;
  resolved_at: string | null;
  /** The order's lines the problem is about, and what they cost (package "After ordering"). */
  items?: { line_id: string; name: string; quantity: number; value_minor: MoneyMinor }[];
  claimed_minor?: MoneyMinor | null;
  /** Set when the automatic rules settled it, without a person. */
  auto_resolved_at?: string | null;
  /** What the automatic rules decided and why: each check and its answer. */
  auto_decision?: {
    outcome?: string;
    stopped_by?: string;
    amount_minor?: MoneyMinor;
    points?: number | null;
    checks?: { check: string; passed: boolean }[];
  } | null;
  events?: {
    action: string;
    from_status: string | null;
    to_status: string | null;
    actor_party: string;
    actor: string | null;
    note: string | null;
    /** An administrators' note the restaurant never sees (review L5). */
    internal?: boolean;
    occurred_at: string;
  }[];
  /** The support case opened with a customer's report, and its answer times (plan S2). */
  case?: {
    id: string;
    reference: string;
    status: string;
    respond_by: string | null;
    resolve_by: string | null;
    first_response_at: string | null;
    response_breached: boolean;
  } | null;
  /** The customer's photos (plan S2); each view goes through the console and is audited. */
  photos?: DisputePhoto[];
  /** Every other report on the same order and how it ended (QA D1, D7). */
  other_disputes?: {
    id: string;
    opened_by_party: "customer" | "restaurant";
    reason_code: string;
    reason: string | null;
    description: string | null;
    status: "open" | "investigating" | "resolved" | "rejected";
    resolution_code: string | null;
    resolution_amount_minor: MoneyMinor | null;
    settled_automatically: boolean;
    created_at: string | null;
    resolved_at: string | null;
  }[];
  /** The same party complained about this order before (QA D7). */
  repeat_complaint?: boolean;
  /** Money already given back on the order, and what can still be (QA D1). */
  given_back_minor?: MoneyMinor;
  refundable_minor?: MoneyMinor;
  /** cash, mpesa, orange_money or airtel_money: a cash payer is paid back by support. */
  payment_method?: string | null;
};

export type DisputePhoto = {
  id: string;
  size_bytes: number;
  added_at: string | null;
  /** Set once the file was deleted under the retention rules. */
  removed_at: string | null;
  removed?: boolean;
  width?: number | null;
  height?: number | null;
  created_at?: string | null;
};

export type DiscountCode = {
  id: string;
  code: string;
  kind: "percent" | "fixed";
  percent_bps: number;
  amount_minor: MoneyMinor;
  currency: string;
  min_subtotal_minor: MoneyMinor;
  max_discount_minor: MoneyMinor | null;
  starts_at: string;
  ends_at: string | null;
  max_uses_total: number | null;
  max_uses_per_customer: number;
  uses_count: number;
  first_order_only: boolean;
  restaurant: string | null;
  city: string | null;
  active: boolean;
  /**
   * Shown to every customer in the app: their "My codes" (plan A2) and the
   * restaurant's offers (plan F4). False unless an administrator sets it.
   */
  advertised: boolean;
  /** Given to this one customer only (plan A2); never advertised. */
  customer: { id: string; name: string } | null;
};

export type LoyaltyTier = MoreLanguageFields<"name"> & {
  id: string;
  code: string;
  name_en: string;
  name_fr: string;
  min_points: number;
  earn_multiplier_percent: number;
};

export type ReferralRow = {
  id: string;
  referrer: string | null;
  referee: string | null;
  status: "pending" | "rewarded" | "void";
  void_code: string | null;
  order_reference: string | null;
  reward_points: number;
  created_at: string;
};

export type SupportCase = {
  id: string;
  reference: string;
  source: string;
  topic_code: string;
  message: string | null;
  priority: "urgent" | "high" | "normal" | "low";
  status: "open" | "acknowledged" | "resolved";
  team: string | null;
  team_code: string | null;
  assignee: string | null;
  requester: string | null;
  order_id: string | null;
  order_reference: string | null;
  opened_at: string;
  respond_by: string;
  resolve_by: string;
  first_response_at: string | null;
  resolved_at: string | null;
  response_breached: boolean;
  resolution_breached: boolean;
  resolution_code: string | null;
  events?: { action: string; actor: string | null; note: string | null; occurred_at: string }[];
};

export type SupportSetup = {
  teams: { id: string; code: string; name: string; active: boolean; members: { id: string; name: string }[] }[];
  targets: { priority: string; response_minutes: number; resolution_minutes: number }[];
};

export type HelpArticle = MoreLanguageFields<"title" | "body"> & {
  id: string;
  slug: string;
  category: string;
  title_en: string;
  title_fr: string;
  body_en: string;
  body_fr: string;
  published: boolean;
  position: number;
  updated_at: string | null;
};

/** One rule per kind of problem, for the automatic resolution (package "After ordering"). */
export type AutoResolutionReason = {
  enabled: boolean;
  max_centimes: number;
  outcome: "points" | "refund";
  charge_restaurant: boolean;
  photo_required: boolean;
};

/** The automatic resolution rules, as the API stores them. */
export type AutoResolutionRules = {
  enabled: boolean;
  reasons: Record<string, AutoResolutionReason>;
  daily_count_per_customer: number;
  daily_centimes_per_customer: number;
  max_claims_30_days: number;
  min_delivered_orders: number;
  within_hours: number;
  reason_choices: string[];
};

/** One message of an order's chat, as support reads it. */
export type AdminChatMessage = {
  id: number;
  from: "customer" | "driver" | "restaurant";
  /** On the restaurant's messages: "driver" or "customer". */
  thread?: "driver" | "customer";
  sender_name: string;
  text: string;
  quick_reply: string | null;
  masked: boolean;
  sent_at: string;
  read_at: string | null;
};

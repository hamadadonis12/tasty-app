import type { MoreLanguageFields } from "@/lib/more-languages";
/**
 * What the API answers for customer lookup, business figures and messages
 * to many people (tracker G-129, G-82, G-74, G-127/#51).
 */

export type CustomerStatus = "active" | "suspended" | "deleted";

/** The colour of a customer's account status. */
export function statusTone(status: CustomerStatus): "good" | "bad" | "neutral" {
  return status === "active" ? "good" : status === "suspended" ? "bad" : "neutral";
}

export type CustomerRow = {
  id: string;
  name: string;
  phone: string | null;
  email: string | null;
  status: CustomerStatus;
  joined_at: string | null;
};

export type CustomerProfile = CustomerRow & {
  first_name: string | null;
  last_name: string | null;
  /** Other customer accounts with the same email (staging report, S20). */
  email_shared_with?: number;
  phone_verified: boolean;
  account: {
    id: string;
    /** Deleted by the customer: shown as such, and no account action applies (NF-166). */
    deleted: boolean;
    deleted_at: string | null;
    suspended: boolean;
    suspended_reason: string | null;
    suspended_at: string | null;
    last_login_at: string | null;
  } | null;
  saved_addresses: number;
  notifications: { order_updates: boolean; offers: boolean };
  orders: {
    total: number;
    delivered: number;
    cancelled: number;
    last_placed_at: string | null;
    spent: { currency: string; orders: number; total_centimes: number }[];
  };
  loyalty: {
    balance: number;
    tier: string;
    goodwill_last_30_days: number;
    goodwill_max_per_grant: number;
    goodwill_max_per_30_days: number;
  };
  /** Null for an administrator who may not open disputes. */
  disputes: {
    id: string;
    order_reference: string | null;
    opened_by: string;
    reason_code: string;
    status: string;
    opened_at: string | null;
  }[] | null;
  /** Null for an administrator who may not open support cases. */
  support_cases: {
    id: string;
    reference: string;
    topic_code: string;
    priority: string;
    status: string;
    order_reference: string | null;
    opened_at: string | null;
  }[] | null;
};

/**
 * Why support gives goodwill points (plan S5), as the API takes it
 * (`reason_code`). The customer sees it as a credit: "Late order credit".
 */
export const GOODWILL_REASONS = ["late_order", "missing_item", "wrong_item", "quality", "other"] as const;

export type GoodwillReason = (typeof GOODWILL_REASONS)[number];

export function isGoodwillReason(value: string): value is GoodwillReason {
  return (GOODWILL_REASONS as readonly string[]).includes(value);
}

export type LedgerEntry = {
  id: string;
  reason: string;
  points: number;
  note: string | null;
  /** A note the system wrote, as a code the console words. */
  note_code: "item_taken_off" | null;
  /** Why support gave goodwill points (plan S5); null on other lines and older gifts. */
  goodwill_reason: GoodwillReason | null;
  order_id: string | null;
  order_reference: string | null;
  by: string | null;
  occurred_at: string | null;
};

export type Analytics = {
  period: { from: string; to: string; days: number; timezone: string; city: { id: string; name: string } | null };
  totals: {
    orders: number;
    delivered: number;
    cancelled: number;
    other: number;
    delivered_percent: number | null;
    cancelled_percent: number | null;
  };
  per_day: { date: string; orders: number; delivered: number; cancelled: number }[];
  average_order_value: { currency: string; orders: number; total_centimes: number; average_centimes: number }[];
  customers: { ordered: number; new: number; returning: number; new_percent: number | null };
  top_restaurants: { id: string; name: string; delivered: number; sales: { currency: string; total_centimes: number }[] }[];
  by_cuisine?: { code: string; name: string; delivered: number; sales: { currency: string; total_centimes: number }[] }[];
  delivery_time: { orders: number; average_minutes: number | null; quick_minutes: number; quick_percent: number | null };
  cancellation_reasons: { code: string; label: string; orders: number; percent: number }[];
};

export type BroadcastRow = MoreLanguageFields<"title" | "body"> & {
  id: string;
  audience: "customers" | "drivers";
  kind: "offers" | "service";
  city: string | null;
  title_en: string;
  body_en: string;
  title_fr: string;
  body_fr: string;
  status: "queued" | "sending" | "sent" | "failed";
  expected_recipients: number;
  recipients: number;
  phones: number;
  sent_by: string | null;
  created_at: string | null;
  finished_at: string | null;
  /** When a batch last moved it on. */
  progress_at: string | null;
  /** Still going out but no progress for a while: it may be resumed. */
  stalled: boolean;
};

export type BroadcastPreview = { people: number; with_app: number; kind: "offers" | "service"; push_configured?: boolean };

export type CityOption = { id: string; name: string };

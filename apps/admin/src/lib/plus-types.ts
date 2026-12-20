import type { MoreLanguageFields } from "@/lib/more-languages";

/**
 * Shapes of TastyLife Plus and the points rules, as the API sends them
 * (docs/ops/tastylife-plus.md).
 */
export type PlusBenefits = {
  free_delivery: {
    enabled: boolean;
    min_order_minor: number;
    city_ids: string[];
    zone_ids: string[];
    max_per_month: number;
    waive: { delivery: boolean; small_order: boolean; busy: boolean };
  };
  points_multiplier_percent: number | null;
  other_perks: boolean;
  perks_en: string | null;
  perks_fr: string | null;
};

export type PlusPlan = MoreLanguageFields<"name" | "description"> & {
  id: string;
  code: string;
  name_en: string;
  name_fr: string;
  description_en: string | null;
  description_fr: string | null;
  price_minor: number;
  currency: string;
  period_days: number;
  benefits: PlusBenefits;
  active: boolean;
  sort: number;
  live_members: number;
};

export type PlusSettings = {
  payments_enabled: boolean;
  reminder_days: number;
  renewal_grace_days: number;
  payment_wait_minutes: number;
  /** Days of free Plus a new customer can start in the app; 0 = off. */
  trial_days?: number;
  provider_connected: boolean;
};

export type PlusMember = {
  id: string;
  customer: { id: string; name: string | null } | null;
  plan: { id: string; name: string; code: string } | null;
  status: "pending_payment" | "active" | "expired" | "failed";
  live: boolean;
  source: "paid" | "trial" | "gift";
  starts_at: string | null;
  ends_at: string | null;
  cancelled: boolean;
  end_reason: string | null;
  price_minor: number;
  currency: string;
  note: string | null;
  created_at: string;
};

export type PointsRules = {
  enabled: boolean;
  points_per_1000_fc: number;
  point_value_centimes: number;
  plus_multiplier_percent: number;
  expiry_months: number;
  expiry_warning_days: number;
  caps: { max_points_per_order: number; max_share_of_food_percent: number; max_earned_per_order: number };
  redeem: {
    quick_points: number[];
    free_delivery_voucher: { enabled: boolean; points: number; valid_days: number };
  };
  /** The monthly order challenge: bonus points at N delivered orders this month. */
  challenge?: { enabled: boolean; milestones: { orders: number; points: number }[] };
  on_time?: { enabled: boolean; late_minutes: number; points: number };
};

export type ZoneOption = { id: string; name: string; city: { name: string } | null };

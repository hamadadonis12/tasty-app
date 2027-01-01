/** What the fleet endpoints answer (apps/api, routes/api_fleet.php). */

export type Me = {
  user: { name: string | null; email: string | null; two_factor?: boolean };
  role: "owner" | "dispatcher" | "accountant";
  fleet: {
    id: string;
    name: string;
    require_shift: boolean;
    is_tastylife?: boolean;
    drivers: number;
    contact_name?: string | null;
    contact_phone?: string | null;
    contact_email?: string | null;
    since?: string | null;
  };
  city: { name: string | null; timezone: string | null; currency: string | null; support_phone?: string | null };
};

export type LiveStatus = "free" | "idle" | "delivering" | "offline" | "paused" | "not_approved";

export type LiveDriver = {
  driver_id: string;
  name: string | null;
  status: LiveStatus;
  vehicle_type: string | null;
  plate: string | null;
  idle_minutes: number;
  delivery_id: string | null;
  step: number;
  location: { lat: number; lng: number; age_seconds: number; is_fresh: boolean } | null;
};

export type LiveDelivery = {
  delivery_id: string;
  order_reference: string | null;
  stage: string;
  step: number;
  restaurant: string | null;
  pickup: { name: string; lat: number | string | null; lng: number | string | null } | null;
  dropoff: { area: string | null; lat: number | null; lng: number | null };
  eta_at: string | null;
  eta_minutes: number | null;
  late: boolean;
  minutes_late: number;
  cash_to_collect_minor: number;
  currency: string;
  can_release: boolean;
  driver: { id: string; name: string | null };
};

export type Alert = {
  kind: "late" | "idle" | "no_signal" | "cash_limit";
  driver_id: string | null;
  delivery_id: string | null;
  name: string | null;
  detail: string;
  minutes: number;
};

export type LiveSnapshot = {
  generated_at: string;
  counts: {
    drivers: number;
    online: number;
    delivering: number;
    free: number;
    idle: number;
    late: number;
    delivered_today: number;
    on_time_percent: number | null;
  };
  drivers: LiveDriver[];
  deliveries: LiveDelivery[];
  alerts: Alert[];
  extra?: LiveExtra | null;
};

export type DeliveryDetail = LiveDelivery & {
  driver: { id: string; name: string | null; vehicle_type: string | null; phone?: string | null };
  timeline: { stage: string; at: string }[];
};

export type DriverRow = {
  driver_id: string;
  name: string | null;
  status: "online" | "delivering" | "offline" | "paused" | "not_approved";
  kyc_status: string;
  vehicle_type: string | null;
  plate: string | null;
  deliveries_7d: number;
  on_time_percent: number | null;
  rating: number | null;
  cash_held_minor: number;
  cash_currency: string;
  cash_level: "none" | "ok" | "warning" | "over";
  papers: "ok" | "expiring" | "expired" | "missing";
};

export type DriverList = {
  summary: { drivers: number; online: number; waiting_approval: number; papers_attention: number; paused: number };
  drivers: DriverRow[];
};

export type DriverProfile = {
  driver_id: string;
  name: string | null;
  phone: string | null;
  status: DriverRow["status"];
  kyc_status: string;
  paused_reason: string | null;
  joined_at: string | null;
  vehicle: { type: string | null; plate: string | null; model: string | null } | null;
  rating: number | null;
  rating_count: number;
  deliveries_30d: number;
  on_time_percent: number | null;
  acceptance_percent: number | null;
  last_7_days: { date: string; deliveries: number }[];
  papers: { type: string; expires_on: string | null; days_left: number | null; renewal_pending: boolean }[];
  papers_state: DriverRow["papers"];
  cash: {
    held: { currency: string; held_minor: number }[];
    limit: { level: string; currency: string; held_minor: number; limit_minor: number | null };
  };
  next_shifts: { id: string; starts_at: string; ends_at: string }[];
};

export type ShiftBoard = {
  date: string;
  timezone: string;
  now_hour: number | null;
  hours: { hour: number; needed: number; booked: number; short: number }[];
  targets: Record<string, number[]>;
  rows: {
    driver_id: string;
    name: string | null;
    shifts: { id: string; starts_at: string; ends_at: string; from: number; to: number; cancellable: boolean }[];
  }[];
};

export type Money = {
  currency: string;
  next_statement_at: string;
  paid_within_days: number | null;
  next_payout: { currency: string; deliveries_minor: number; tips_minor: number; cash_held_minor: number; estimate_minor: number }[];
  cash_by_driver: { driver_id: string; name: string | null; held_minor: number; currency: string; limit_minor: number | null; level: string }[];
  fleet_holds: { currency: string; held_minor: number }[];
  fleet_cash_recent: { kind: string; amount_minor: number; currency: string; note: string | null; occurred_at: string | null; by: string | null }[];
  statements: {
    period_start: string;
    period_end: string;
    currency: string;
    drivers: number;
    gross_minor: number;
    net_minor: number;
    status: "paid" | "issued" | "part_paid";
  }[];
};

export type Member = { id: number; name: string | null; email: string | null; role: "owner" | "dispatcher" | "accountant"; last_login_at: string | null };

/** A driver the company added by name and phone, not signed up yet (portal redesign, Dec 2026). */
export type DriverInvite = {
  id: string;
  name: string;
  phone: string;
  vehicle_type: "moto" | "bicycle" | "car";
  plate: string | null;
  added_at: string | null;
  language?: string | null;
  sms_sent_at?: string | null;
};

/* --- Portal redesign (Dec 2026): apps/api FleetPortalController ---------- */

export type Sidebar = {
  badges: { live: number; drivers: number; money: number; shifts: number };
  on_shift: { now: number; planned: number; ask_more: { drivers: number; by: string } | null };
};

export type LiveExtra = {
  planned_now: number;
  short_now: number;
  delivered_last_week: number;
  cash: { held_minor: number; currency: string; drivers: number; over_limit: number };
  hourly_delivered: number[];
  hourly_on_time: (number | null)[];
};

export type SearchResult = {
  drivers: { driver_id: string; name: string | null; plate: string | null }[];
  deliveries: { delivery_id: string; order_reference: string | null; driver_id: string | null; driver: string | null; stage: string }[];
};

export type WeekShift = { id: string; starts_at: string; ends_at: string; checked_in_at: string | null; late_check_in: boolean; cancellable: boolean };

export type ShiftRequest = {
  id: string;
  kind: "swap" | "day_off";
  status: "pending" | "approved" | "declined" | "withdrawn";
  driver: { id: string | null; name: string | null };
  shift: WeekShift | null;
  day: string | null;
  note: string | null;
  decision_note: string | null;
  asked_at: string | null;
  decided_at: string | null;
};

export type ShiftWeek = {
  week_start: string;
  timezone: string;
  days: {
    date: string;
    today: boolean;
    slots: { slot: "lunch" | "dinner" | "late"; starts_at: string; ends_at: string; asked: number; planned: number; short: number; over: boolean; worked: number | null }[];
  }[];
  people: { driver_id: string; name: string | null; shifts: WeekShift[] }[];
  requests: ShiftRequest[];
  rules: { late_check_in_minutes: number; drivers_see_shifts_in: string; swap: string };
  can_copy_last_week: boolean;
};

export type DriverDetail = {
  week: {
    deliveries: number;
    deliveries_last_week: number;
    on_time_percent: number | null;
    on_time_last_week: number | null;
    earned_minor: number;
    currency: string;
    daily: number[];
  };
  deliveries: {
    delivery_id: string;
    order_reference: string | null;
    restaurant: string | null;
    area: string | null;
    stage: string;
    picked_up_at: string | null;
    delivered_at: string | null;
    minutes: number | null;
    late: boolean;
    local_date: string;
  }[];
  shift_now: { starts_at: string; ends_at: string; checked_in_at: string | null } | null;
  next_shift: { starts_at: string; ends_at: string } | null;
  last_hand_in: { amount_minor: number; currency: string; at: string | null } | null;
  terms: { version: string; accepted_at: string | null } | null;
  notes: { id: string; body: string; by: string | null; at: string | null }[];
};

export type StatementWeek = {
  week: string;
  period_start: string;
  period_end: string;
  currency: string;
  drivers: number;
  deliveries: number;
  fees_minor: number;
  refunds_minor: number;
  net_minor: number;
  status: "paid" | "issued" | "part_paid";
  paid_at: string | null;
};

export type SupportChat = {
  id: string;
  reference: string | null;
  status: string;
  messages: { id: string; author: "customer" | "agent" | "system"; body: string | null; code: string | null; at: string | null }[];
} | null;

export type StatementDetail = Omit<StatementWeek, "drivers"> & {
  payment_reference: string | null;
  refunds_count: number;
  lines: { kind: "fees" | "refund" | "bonus"; day: string; count: number; amount_minor: number; reason: string | null; order_reference: string | null }[];
  by_driver: { driver_id: string | null; name: string | null; deliveries: number; net_minor: number }[];
};

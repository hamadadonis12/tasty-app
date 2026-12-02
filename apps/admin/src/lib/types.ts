/**
 * The shapes the admin API returns.
 *
 * Written from the live responses rather than from the controllers, so a field
 * the API stopped sending shows up here as a type error at the page that reads
 * it rather than as `undefined` rendered into a table.
 */

export type Dashboard = {
  orders: { live: number; delivered_today: number; cancelled_today: number };
  deliveries: { in_flight: number; stuck: number; unassigned: number };
  drivers: { online: number; offline: number; awaiting_kyc: number; stale_location: number };
  dispatch: {
    offers_today: number;
    accepted_today: number;
    /** Null when no offers have been made today. */
    acceptance_rate: number | null;
    failed_attempts_today: number;
  };
  restaurants: { active: number; pending: number; suspended: number };
  promotions: { active: number; scheduled: number };
  earnings: { paid_today_centimes: number; entries_today: number };
  /** The last 14 days, Kinshasa calendar, quiet days included. Absent from older API builds. */
  trend?: { date: string; orders: number; delivered: number; revenue_centimes: number }[];
  /** Best-selling restaurants over the last 30 days. */
  top_restaurants?: { name: string; orders: number; revenue_centimes: number }[];
};

export type DeliveryStage =
  | "offerPending"
  | "assigned"
  | "toRestaurant"
  | "atRestaurant"
  | "pickedUp"
  | "toCustomer"
  | "arrived"
  | "handover"
  | "delivered"
  | "cancelled"
  | "reassigned";

export type DeliveryRow = {
  id: string;
  stage: DeliveryStage;
  stage_label: string;
  order_reference: string | null;
  restaurant: string | null;
  branch: string | null;
  driver: { name: string; vehicle: string | null } | null;
  branch_h3: string | null;
  customer_h3: string | null;
  pickup_eta_at: string | null;
  dropoff_eta_at: string | null;
  payout_centimes: number;
  assigned_at: string | null;
  delivered_at: string | null;
  cancellation_reason: string | null;
  updated_at: string | null;
};

export type DeliveryEvent = {
  from: string | null;
  to: string;
  actor_type: string | null;
  reason: string | null;
  occurred_at: string;
};

/**
 * One delivery in full.
 *
 * Note what is absent: there is no handover code and no customer address. An
 * administrator can see that a delivery is stuck and who is carrying it; they
 * cannot read the code that completes it, because an endpoint that returned
 * one here would make every console session a way to collect somebody else's
 * order.
 */
export type Delivery = DeliveryRow & {
  events: DeliveryEvent[];
  /** The driver asked operations for help (audit NF-102). */
  help_requested_at?: string | null;
  help_reason?: string | null;
  handover?: {
    locked: boolean;
    attempts_remaining: number | null;
    attempts?: { result: string; attempted_at: string }[];
  };
  /** Who was asked to take it (audit NF-137). */
  offers?: {
    id: string;
    driver: string;
    rank: number;
    status: string;
    offered_at: string;
    expires_at: string;
    responded_at: string | null;
  }[];
  /** Each search for a driver, and why drivers were passed over. */
  dispatch_attempts?: {
    ring_reached: number;
    candidates_found: number;
    outcome: string;
    occurred_at: string;
    rejections: { driver: string; reason: string }[];
  }[];
};

/** A finished order that no driver is carrying yet. */
export type AwaitingDispatch = {
  id: string;
  reference: string;
  status: string;
  restaurant: string | null;
  branch: string | null;
  total_centimes: number;
  placed_at: string | null;
  ready_for_seconds: number | null;
};

export type KycStatus = "pending" | "approved" | "rejected" | "suspended";

export type DriverRow = {
  id: string;
  name: string;
  phone: string | null;
  managed_by: string | null;
  kyc_status: KycStatus;
  kyc_reason: string | null;
  kyc_decided_at: string | null;
  availability: "online" | "offline";
  is_online: boolean;
  suspended: boolean;
  vehicle: { type: string | null; plate: string | null } | null;
  location: {
    h3_cell: string | null;
    recorded_at: string | null;
    is_fresh: boolean;
    seconds_since_fix: number | null;
  } | null;
  active_delivery: { id: string; stage: string; order_reference: string | null } | null;
};

export type Driver = DriverRow & {
  vehicles: { id: string; type: string; plate: string | null; active: boolean }[];
  kyc_history: {
    status: string;
    reason: string | null;
    decided_by: string | null;
    decided_at: string | null;
  }[];
  documents: { id: string; kind: string; status: string; uploaded_at: string | null }[];
};

export type DriverLocation = {
  driver_id: string;
  name: string;
  availability: "online" | "offline";
  vehicle_type: string | null;
  location: {
    lat: number;
    lng: number;
    accuracy_m: number | null;
    recorded_at: string;
    age_seconds: number;
  } | null;
};

export type RestaurantStatus = "pending" | "active" | "suspended";

export type RestaurantRow = {
  id: string;
  name: string;
  slug: string;
  status: RestaurantStatus;
  status_reason: string | null;
  is_orderable: boolean;
  branch_count: number;
};

export type Restaurant = RestaurantRow & {
  branches: {
    id: string;
    name: string;
    address: string | null;
    status: string;
    h3_cell: string | null;
    timezone: string | null;
    is_open: boolean;
    next_opening_at: string | null;
  }[];
  members: { name: string; email: string; role: string; suspended: boolean }[];
};

export type PromotionState = "draft" | "scheduled" | "active" | "paused" | "stopped" | "expired";

export type Promotion = {
  id: string;
  type: string;
  restaurant: string | null;
  restaurant_status: string | null;
  branch: string | null;
  placement: string;
  placement_label: string;
  priority: number;
  state: PromotionState;
  state_label: string;
  starts_at: string | null;
  ends_at: string | null;
  within_window: boolean;
  created_by: string | null;
  updated_by: string | null;
  created_at: string | null;
};

export type DispatchOffer = {
  id: string;
  driver: string | null;
  order_reference: string | null;
  status: string;
  rank: number;
  score: number;
  offered_at: string | null;
  expires_at: string | null;
  responded_at: string | null;
};

export type AuditEntry = {
  id: string;
  action: string;
  actor: string | null;
  actor_role: string | null;
  subject_type: string | null;
  /** Which record (audit NF-139). Absent from older API builds. */
  subject_id?: string | null;
  subject_label?: string | null;
  reason: string | null;
  before: Record<string, unknown> | null;
  after: Record<string, unknown> | null;
  ip_address: string | null;
  created_at: string;
};

export type AdminUser = {
  id: string;
  name: string;
  email: string | null;
  role: string;
  role_label: string;
  permissions: string[];
  two_factor_enabled?: boolean;
  /** This console is closed to the account until two-factor is on. */
  two_factor_required?: boolean;
};

/** One row of the order search (audit NF-135). */
export type AdminOrderRow = {
  id: string;
  reference: string;
  status: string;
  status_label: string;
  restaurant: string | null;
  branch: string | null;
  customer_name: string | null;
  item_count: number;
  total_centimes: number;
  currency: string;
  placed_at: string | null;
};

export type AdminOrderDetail = {
  id: string;
  reference: string;
  status: string;
  status_label: string;
  restaurant: string | null;
  branch: string | null;
  customer: { name: string; phone: string | null } | null;
  delivery_area: string;
  payment_state: string;
  currency: string;
  subtotal_centimes: number;
  delivery_fee_centimes: number;
  total_centimes: number;
  placed_at: string | null;
  delivered_at: string | null;
  cancelled_at: string | null;
  cancellation_reason: string | null;
  cancellation_code: string | null;
  cancellation_message: string | null;
  items: {
    name: string;
    quantity: number;
    unit_price_centimes: number;
    line_total_centimes: number;
    notes: string | null;
    modifiers: { name: string; price_delta_centimes: number }[];
  }[];
  events: { from: string | null; to: string; by: string | null; by_name: string | null; reason: string | null; occurred_at: string }[];
  deliveries: { id: string; stage: string; stage_label: string; driver: string | null }[];
};

export type FeatureFlag = {
  name: string;
  description: string;
  rollout_percent: number;
  override: "on" | "off" | null;
};

export type PromotionPreviewRow = {
  restaurant: string;
  branch: string;
  promoted: boolean;
  priority: number | null;
  orderable: boolean;
};


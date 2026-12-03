import type { Assert, Corrected, ResponseData, ResponseItem, SameFields } from "@tastylife/types";

/**
 * The shapes the admin API returns.
 *
 * Taken from the types generated from the API's own OpenAPI document wherever
 * that document describes the answer (tracker NF-128). The hand-written
 * versions had drifted: driver documents were read as `kind`/`uploaded_at`
 * (the API sends `type`/`reviewed_at`), the verification history as
 * `status`/`decided_by` (the API sends `from`/`to`/`occurred_at`), and
 * `documents` was typed as always present when the API leaves it out for an
 * administrator who may not review identity papers - which crashed the
 * driver page for them.
 *
 * Where the document is wrong about a type, {@link Corrected} says so field
 * by field, checked against the API code. Where it does not describe an answer
 * yet (the paginated lists and a few detail pages say only "an object"), the
 * type is still written here; a {@link SameFields} check at the end catches a
 * field added or dropped on either side wherever the document names them.
 */

/** Includes the 14-day trend and the top restaurants, which the API always sends. */
export type Dashboard = ResponseData<"admin.dashboard">;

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

/** The API describes a driver both ways: the roster row, and in full. */
type ApiDriverEither = ResponseData<"admin.drivers.show">;
type ApiDriver = Extract<ApiDriverEither, { vehicles: unknown }>;
type ApiDriverRow = Exclude<ApiDriverEither, { vehicles: unknown }>;

/** A roster row. */
export type DriverRow = Corrected<ApiDriverRow, { kyc_status: KycStatus; availability: "online" | "offline" }>;

/**
 * One driver in full. `documents` only reaches an administrator who may
 * review identity papers (drivers.kyc.review); the document lists it as
 * always present.
 */
export type Driver = Corrected<
  ApiDriver,
  {
    kyc_status: KycStatus;
    availability: "online" | "offline";
    documents?: ApiDriver["documents"];
    /** The phones the driver uses the app on; the push token never leaves the API. */
    devices: DriverDevice[];
  }
>;

export type DriverDevice = {
  platform: "ios" | "android" | "huawei" | "web";
  model: string | null;
  os_version: string | null;
  app_version: string | null;
  push: boolean;
  push_service: "fcm" | "hms" | null;
  signed_up_on: boolean;
  last_seen_at: string | null;
};

/** `vehicle_type` is empty for a driver with no active vehicle. */
export type DriverLocation = Corrected<
  ResponseItem<"admin.drivers.live-locations">,
  { availability: "online" | "offline"; vehicle_type: string | null }
>;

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
  phone: string | null;
  role: string;
  role_label: string;
  permissions: string[];
  two_factor_enabled: boolean;
  /** This console is closed to the account until two-factor is on. */
  two_factor_required: boolean;
  /**
   * While an administrator is in the grace period to turn two-factor on
   * (audit G-69): when it ends. Null otherwise, and from older servers.
   */
  two_factor_grace_ends_at?: string | null;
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
  customer_name: string | null;
  item_count: number;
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
  /** Cash taken at the door for a cash order, once delivered. */
  cash_collected_centimes: number | null;
  cash_collected_at: string | null;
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

export type FeatureFlag = Corrected<ResponseItem<"admin.features.index">, { override: "on" | "off" | null }>;

export type PromotionPreview = ResponseData<"admin.promotions.preview">;
export type PromotionPreviewRow = PromotionPreview["results"][number];

/** An account found by the account search (audit NF-006). */
export type Account = Corrected<ResponseItem<"admin.accounts.index">, { id: string; email: string | null }>;

/*
 * Field-name checks for answers still typed by hand. Each line stops
 * compiling when the API and this file no longer name the same fields.
 */
export type FieldChecks = [
  Assert<SameFields<AdminOrderDetail, ResponseData<"admin.orders.show">>>,
  Assert<SameFields<AdminUser, ResponseData<"auth.me">["user"]>>,
];


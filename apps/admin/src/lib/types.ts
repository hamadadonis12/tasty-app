import type { Assert, Corrected, ResponseData, ResponseItem, SameFields } from "@tastylife/types";

import type { TeamCatalogue, TeamMember } from "./team-types";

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
  /** Carried together with other orders by the same driver (G-124). */
  group?: { id: string; deliveries: { id: string; order_reference: string | null; stage: string }[] } | null;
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
/**
 * The driver's photo of the hand-over (feature #41). The console opens it
 * through its own authenticated route (/delivery-proof/{delivery}); the API
 * sends it no link.
 */
export type DeliveryProof = {
  taken_at: string | null;
  left_at_door: boolean;
  /** Still kept; false once deleted under the retention rules. */
  has_photo?: boolean;
  /** Always null for the console. */
  photo_url: string | null;
  photo_expires_at: string | null;
  /** Deleted after the retention period. */
  removed_at: string | null;
};

export type Delivery = DeliveryRow & {
  events: DeliveryEvent[];
  proof?: DeliveryProof | null;
  /** The driver asked operations for help (audit NF-102). */
  help_requested_at?: string | null;
  help_reason?: string | null;
  /** Handed to operations by the system (report R1, P3, bug 6): no_driver, stuck, stuck_with_food. */
  escalated_at?: string | null;
  escalation_reason?: string | null;
  /** "Mark delivered" is offered once the driver has the food (report R5). */
  can_mark_delivered?: boolean;
  completed_by_operations?: boolean;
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
  /** Where the status may go next (audit G-176). Absent from older API builds. */
  allowed_statuses?: RestaurantStatus[];
  /** The owner asked to go live (audit G-120). */
  setup_submitted_at?: string | null;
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
    /** Accepting orders by itself, and who decided (restaurant ops, item 3). */
    auto_accept?: { enabled: boolean; owner_choice: boolean; override: "on" | "off" | null; note: string | null };
  }[];
  members: {
    /** The account, for "Resend invitation" (staging report, finding 2). */
    user_id: string;
    name: string;
    email: string;
    role: string;
    suspended: boolean;
    has_signed_in: boolean;
    invitation_sent_at: string | null;
    invitation_expired: boolean;
  }[];
  /** The owner's setup checklist (audit G-120). */
  setup?: SetupChecklist;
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
  /** Offered as a second order to a driver already on their way (G-124). */
  grouped_with_reference?: string | null;
  group_extra_minutes?: number | null;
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
  /** An administrator's roles, by name (tracker B1). */
  admin_roles: string[];
  /** The cities an administrator is limited to; empty for every city. */
  admin_cities: { id: string; name: string }[];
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
  /** Ordered for later (G-124): the time the customer chose. */
  scheduled_for?: string | null;
  /** The orders list of the portal redesign; absent from older APIs. */
  zone?: string | null;
  payment_method?: string | null;
  stage?: string | null;
  progress?: number;
  driver?: { name: string | null; company: string | null } | null;
  flag?: { kind: "late" | "no_driver"; minutes: number } | { kind: "refund"; amount_minor: number; refunded: boolean } | null;
};

/** GET /admin/orders/views: how many orders each view holds, and the filters' choices. */
export type OrderViews = {
  counts: Record<"all" | "live" | "late" | "no_driver" | "cancelled" | "refunds", number>;
  zones: { id: string; name: string }[];
  restaurants: { id: string; name: string }[];
};

/** VAT kept with an order (audit G-115). */
export type OrderTax = { tax_centimes: number; rate_basis_points: number | null; inclusive: boolean; label: string | null };

/** Something taken off an order after it was placed (audit G-131). */
export type OrderAdjustment = {
  id: string;
  item: string;
  quantity: number;
  reason: string;
  amount_centimes: number;
  tax_centimes: number;
  refund_status: "none" | "due";
  refund_centimes: number;
  created_at: string | null;
};

/** A delivery the driver could not hand over (audit G-131). */
export type DeliveryFailure = {
  id: string;
  reason: string;
  customer_message: string;
  note: string | null;
  has_photo: boolean;
  lat: number | null;
  lng: number | null;
  food_instruction: "return" | "discard";
  reported_at: string;
  status: "open" | "returned" | "discarded";
  resolution_note: string | null;
  refund_due: boolean;
  resolved_at: string | null;
  resolved_by: string | null;
  driver: string | null;
  order: {
    id: string;
    reference: string;
    status: string;
    restaurant: string | null;
    customer_name: string | null;
    /** Always masked ("••••••••4567", NF-169); "Show number" asks for it in full. */
    customer_phone: string | null;
    total_centimes: number;
    payment_state: string;
  } | null;
};

/** A risk rule's flag (audit G-118). */
export type RiskFlag = {
  id: string;
  rule:
    | "failed_handover"
    | "cancellations"
    | "new_account_cash"
    | "shared_device"
    | "repeated_claims"
    // Trust and safety v2 (enterprise gaps B4).
    | "velocity"
    | "app_integrity"
    | "mock_location";
  subject_type: string;
  details: Record<string, unknown> | null;
  status: "open" | "cleared" | "confirmed";
  /** `phone` is masked ("••••••••4567", NF-169); `id` opens the customer's page. */
  customer: { id: string; name: string | null; phone: string | null; joined_at: string | null } | null;
  driver: { id: string; name: string | null } | null;
  order: { id: string; reference: string; status: string; total_centimes: number; on_risk_hold: boolean } | null;
  resolution_note: string | null;
  resolved_by: string | null;
  resolved_at: string | null;
  raised_at: string | null;
  updated_at: string | null;
};

export type RiskSettings = {
  hold_before_dispatch: boolean;
  failed_handover: { enabled: boolean; count: number; window_hours: number };
  cancellations: { enabled: boolean; count: number; window_days: number };
  new_account_cash: { enabled: boolean; account_age_days: number; order_total_centimes: number };
  shared_device: { enabled: boolean; accounts: number };
};

/** Delivery fee rules and tax rates (audit G-115). */
export type FeeRule = {
  id: string;
  name: string;
  zone: { id: string; name: string } | null;
  base_fee_centimes: number;
  per_ring_centimes: number;
  max_fee_centimes: number | null;
  distance_bands: { up_to_rings: number; fee_centimes: number }[] | null;
  minimum_order_centimes: number | null;
  small_order_threshold_centimes: number | null;
  small_order_fee_centimes: number | null;
  currency: string;
  active: boolean;
  updated_at: string | null;
};

export type TaxRate = {
  id: string;
  country_code: string;
  city: string | null;
  label: string;
  rate_basis_points: number;
  inclusive: boolean;
  applies_to_fees: boolean;
  active: boolean;
  updated_at: string | null;
};

/** Busy-time delivery fee rules (tracker G-124, #59). */
export type BusyFeeRule = {
  id: string;
  name: string;
  city: { id: string; name: string } | null;
  /** 0 = Monday ... 6 = Sunday. */
  days: number[] | null;
  starts_at: string | null;
  ends_at: string | null;
  demand_ratio_basis_points: number | null;
  demand_min_waiting: number;
  surcharge_type: "fixed" | "percent";
  surcharge_value: number;
  max_surcharge_centimes: number | null;
  currency: string;
  driver_share_basis_points: number;
  active: boolean;
  updated_at: string | null;
};

export type PricingCity = {
  id: string;
  name: string;
  timezone: string;
  currency: string;
  demand: { waiting: number; online: number; measured_at: string } | null;
};

export type Pricing = {
  fee_rules: FeeRule[];
  tax_rates: TaxRate[];
  busy_fee_rules: BusyFeeRule[];
  cities: PricingCity[];
  zones: { id: string; name: string; active: boolean }[];
  fallback: { base_fee_centimes: number; per_ring_centimes: number; max_fee_centimes: number };
};

/** A restaurant's setup checklist (audit G-120). */
export type SetupChecklist = {
  ready: boolean;
  submitted_at: string | null;
  steps: { key: "profile" | "branch" | "hours" | "menu"; done: boolean }[];
};

export type RestaurantApplication = {
  id: string;
  restaurant_name: string;
  contact_name: string;
  email: string;
  phone: string;
  city: string;
  address: string;
  cuisine: string | null;
  branch_count: number;
  message: string | null;
  status: "submitted" | "approved" | "rejected";
  decision_reason: string | null;
  decided_by: string | null;
  decided_at: string | null;
  submitted_at: string | null;
  /** The same email sent the form again while this was open (staging report, finding 8). */
  resubmissions?: {
    at: string;
    restaurant_name: string;
    contact_name: string;
    phone: string;
    city: string;
    address: string;
    cuisine: string | null;
    branch_count: number;
    message: string | null;
  }[];
  resubmitted_at?: string | null;
  restaurant: { id: string; name: string; status: string; setup: SetupChecklist } | null;
};

/** An approved document that expires soon or has (audit G-121). */
export type ExpiringDocument = {
  document_id: string;
  type: string;
  expires_on: string;
  days_left: number;
  expired: boolean;
  required: boolean;
  renewal_pending: boolean;
  driver: { id: string; name: string | null; availability: string } | null;
};

export type AdminOrderDetail = {
  id: string;
  reference: string;
  status: string;
  status_label: string;
  /** The same list fields as an order row (zone, stage, progress, driver, flag). */
  zone?: string | null;
  stage?: string | null;
  progress?: number;
  driver?: { name: string | null; company: string | null } | null;
  flag?: { kind: "late" | "no_driver"; minutes: number } | { kind: "refund"; amount_minor: number; refunded: boolean } | null;
  restaurant: string | null;
  branch: string | null;
  customer_name: string | null;
  item_count: number;
  /** `phone` is masked ("••••••••4567"); "Show number" asks for it in full. */
  customer: { name: string; phone: string | null } | null;
  delivery_area: string;
  payment_state: string;
  /** cash, mpesa, orange_money or airtel_money, chosen at checkout (tracker CA-14). */
  payment_method: string;
  /** A mobile-money order waits for its payment until then (tracker RM-21). */
  payment_due_at: string | null;
  paid_at: string | null;
  currency: string;
  subtotal_centimes: number;
  delivery_fee_centimes: number;
  small_order_fee_centimes: number;
  /** Busy-time delivery fee and the driver's part of it (tracker G-124). */
  busy_fee_centimes?: number;
  busy_fee_driver_share_centimes?: number;
  busy_fee_rule_id?: string | null;
  tax: OrderTax;
  fulfilment: "delivery" | "pickup";
  adjustments: OrderAdjustment[];
  delivery_failures: DeliveryFailure[];
  /** Waiting for a risk review before dispatch (audit G-118). */
  on_risk_hold: boolean;
  risk_flags: { id: string; rule: string; details: Record<string, unknown> | null }[];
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
  deliveries: {
    id: string;
    stage: string;
    stage_label: string;
    driver: string | null;
    proof?: DeliveryProof | null;
    /** When the driver entered the customer's handover code and it matched (QA D7). */
    code_confirmed_at?: string | null;
    delivered_at?: string | null;
  }[];
  /** Ordered for later (G-124): the time chosen, and when it reached the kitchen. */
  scheduled_for?: string | null;
  released_at?: string | null;
  /** The driver's tip (#54): not part of the total, all the driver's. */
  tip_centimes?: number;
  tip_source?: "checkout" | "after_delivery" | null;
  tip_added_at?: string | null;
  /** The customer asked for it to be left at the door (#41). */
  leave_at_door?: boolean;
  /** Refunds, points and credits settled on its reported problems (QA D1, D8). */
  refunds?: {
    dispute_id: string;
    resolution_code: string;
    amount_centimes: number;
    currency: string;
    route: "points" | "mobile_money" | "support_pays" | null;
    charged_to_restaurant: boolean | null;
    agreed_at: string | null;
    expected_by: string | null;
  }[];
  /** The discount and who pays it (QA R3). */
  discount?: {
    total_centimes: number;
    offer_centimes: number;
    code_centimes: number;
    points_centimes: number;
    restaurant_pays_centimes: number;
    tastylife_pays_centimes: number;
  };
};

/** A feature switch, with its per-city switches (tracker G-124). */
export type FeatureFlag = Corrected<
  ResponseItem<"admin.features.index">,
  {
    override: "on" | "off" | null;
    cities?: { id: string; name: string; override: "on" | "off" | null; active: boolean }[];
  }
>;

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
  // The Team page (tracker B1).
  Assert<SameFields<TeamMember, ResponseItem<"admin.team.members">>>,
  Assert<SameFields<TeamCatalogue, ResponseData<"admin.team.roles">>>,
];


/** Partner apps, keys and webhooks (tracker G-126). */
export type PartnerKey = {
  id: string;
  name: string;
  prefix: string;
  last_four: string;
  active: boolean;
  last_used_at: string | null;
  expires_at: string | null;
  revoked_at: string | null;
  created_at: string | null;
};

export type PartnerWebhook = {
  id: string;
  url: string;
  event_types: string[];
  active: boolean;
  consecutive_failures: number;
  disabled_at: string | null;
  disabled_reason: string | null;
  last_success_at: string | null;
  last_failure_at: string | null;
};

export type PartnerApp = {
  id: string;
  name: string;
  description: string | null;
  scopes: string[];
  platform_wide: boolean;
  active: boolean;
  restaurants: { id: string; name: string }[];
  keys: PartnerKey[];
  webhooks: PartnerWebhook[];
  created_at: string | null;
};

export type Partners = {
  apps: PartnerApp[];
  scopes: string[];
  event_types: string[];
  webhooks_enabled: boolean;
};

export type PartnerWebhookDelivery = {
  id: string;
  event_id: string;
  event_type: string;
  status: "pending" | "succeeded" | "failed" | "dead";
  attempts: number;
  next_attempt_at: string | null;
  last_status_code: number | null;
  last_error: string | null;
  last_duration_ms: number | null;
  delivered_at: string | null;
  created_at: string | null;
};

/** Network access to the admin console (docs/ops/admin-vpn.md). */
export type NetworkAllowance = {
  id: string;
  cidr: string;
  label: string;
  source: "manual" | "vpn" | "request";
  added_by: string | null;
  created_at: string | null;
  expires_at: string | null;
  revoked_at: string | null;
  revoked_by: string | null;
  revoke_reason: string | null;
  in_force: boolean;
  covers_vpn: boolean;
};

export type AdminAccessRequest = {
  id: string;
  status: "unconfirmed" | "waiting" | "approved" | "denied" | "expired";
  address: string;
  user_agent: string | null;
  requester: { id: string; name: string; email: string };
  is_yours: boolean;
  requested_at: string | null;
  confirmed_at: string | null;
  decided_at: string | null;
  decided_by: string | null;
  decision_reason: string | null;
};

export type NetworkAccess = {
  your_address: string | null;
  enforced: boolean;
  vpn_range: string | null;
  fixed_ranges: string[];
  allowances: NetworkAllowance[];
  ended: NetworkAllowance[];
  waiting: AdminAccessRequest[];
  recent: AdminAccessRequest[];
  durations: string[];
};

/** One in-app call of an order, for support (docs/ops/in-app-calls.md). No recording exists. */
export type AdminCallLogEntry = {
  id: string;
  caller: "customer" | "driver";
  caller_name: string;
  callee_name: string;
  status: "ringing" | "active" | "ended" | "declined" | "missed" | "cancelled" | "failed";
  end_reason: string | null;
  ended_by: string | null;
  started_at: string | null;
  answered_at: string | null;
  ended_at: string | null;
  duration_seconds: number | null;
};

/** GET /admin/orders/{id}/overview: the order page of the portal redesign. */
export type OrderOverview = {
  steps: { key: "placed" | "accepted" | "ready" | "picked_up" | "delivered"; at: string | null }[];
  cancelled_at: string | null;
  late_minutes: number | null;
  people: {
    customer: { id: string; name: string; phone: string | null; area: string | null } | null;
    restaurant: { id: string | null; name: string | null; branch: string | null; ready_by: string | null; ready_at: string | null } | null;
    driver: {
      id: string;
      name: string | null;
      phone: string | null;
      company: string | null;
      vehicle: string | null;
      rating: number | null;
      live_orders: number;
      delivery_id: string | null;
      can_reassign: boolean;
    } | null;
  };
  live: {
    driver: { lat: number; lng: number; at: string | null } | null;
    restaurant: { lat: number; lng: number } | null;
    customer: { lat: number; lng: number } | null;
    heading_to: "restaurant" | "customer";
    km_left: number | null;
    arrives_at: string | null;
  } | null;
  cancel: { limit_minor: number; needs_approval: boolean; may_approve?: boolean; parts_given_minor?: number; waiting: { id: string; by: string | null; at: string | null; who_pays: string } | null };
  money: {
    currency: string;
    customer_paid: number;
    payment_method: string | null;
    restaurant_gets: number;
    commission_percent: number | null;
    driver_gets: number;
    driver_company: string | null;
    tastylife_keeps: number;
    tip: number;
  };
};

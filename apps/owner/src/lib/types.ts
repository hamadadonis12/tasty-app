import type { Corrected, ResponseData, ResponseItem } from "@tastylife/types";

import type { AutoAccept, BusyState, PauseState, SpecialDay } from "./ops-types";

/**
 * What the Owner API returns.
 *
 * Taken from the types generated from the API's OpenAPI document wherever
 * that document describes the answer (tracker NF-128). The hand-written
 * versions had drifted: the report lacked `currency` and each cancellation
 * line's `code`, and treated the daily and best-seller lists as optional
 * when the API always sends them.
 *
 * Where the document is wrong about a type, {@link Corrected} says so field
 * by field, checked against the API code - it can only correct fields the API
 * has. The dashboard and the order answers are not described by the document
 * yet (it says "an object"), so those are still written out here.
 */

type ApiRestaurant = ResponseItem<"owner.restaurants.index">;

/** The document types `is_open` as text and the live count as always empty. */
export type Branch = Corrected<
  ApiRestaurant["branches"][number],
  { is_open: boolean; live_order_count: number | null }
>;

export type Restaurant = Corrected<ApiRestaurant, { branches: Branch[] }>;

export type DashboardAlert = {
  type: string;
  count: number;
  message: string;
};

export type Dashboard = {
  scope: string;
  read_only: boolean;
  live_orders: number;
  orders_by_status: Record<string, number>;
  /** Null for people who may not see money (audit OP-06). */
  revenue_today_centimes: number | null;
  /** Each currency apart, never added together (audit NF-127). */
  revenue_today_by_currency?: Record<string, number> | null;
  delivered_today: number;
  cancelled_today: number;
  alerts: DashboardAlert[];
};

export type OrderDriver = {
  display_name: string | null;
  vehicle_type: string | null;
  vehicle_label: string | null;
  vehicle_plate: string | null;
  pickup_eta_at: string | null;
  stage: string | null;
  stage_label: string | null;
  /** The four digits the driver shows at the counter; null once collected. */
  pickup_code?: string | null;
  /** Masked calls: whether a call can go through TastyLife at all. */
  contact?: { available: boolean; method?: string; reason?: string };
};

export type OrderSummary = {
  id: string;
  reference: string;
  status: string;
  status_label: string;
  placed_at: string | null;
  /** When the kitchen accepted it. Absent from older API builds. */
  accepted_at?: string | null;
  ready_at: string | null;
  delivered_at: string | null;
  total_centimes: number;
  /** CDF or USD, from the order itself. Absent from older API builds. */
  currency?: string;
  item_count: number;
  customer_name: string | null;
  /** The stages this order may move to. Rendered; never decided here. */
  available_stages: string[];
  driver: OrderDriver | null;
  branch?: { id: string; name: string } | null;
  /** paid, awaiting_payment, cash_on_delivery, refund_required or refunded. */
  payment_state?: string;
  /** cash, mpesa, orange_money or airtel_money. */
  payment_method?: string;
  /** Ordered for later (G-124): the time the customer chose. */
  scheduled_for?: string | null;
  /** While still scheduled: about when the kitchen gets it. */
  releases_at?: string | null;
  /** When it was sent to the kitchen. */
  released_at?: string | null;
  /** The customer's tip for the driver (#54). Never the restaurant's money. */
  driver_tip_centimes?: number;
  /** The preparation time the kitchen accepted it with (restaurant ops, item 3). */
  preparation_minutes?: number | null;
  /** When the kitchen said it would be ready: "Ready by" on the ticket. */
  estimated_ready_at?: string | null;
  /** The arrival time first given to the customer. */
  promised_arrival_at?: string | null;
  /** A new order: minutes to offer when accepting, from this branch's similar orders. Null: the default. */
  suggested_preparation_minutes?: number | null;
  /** Collected by the customer, or delivered by a driver (G-131). */
  fulfilment?: "delivery" | "pickup";
};

export type OrderLine = {
  name: string;
  quantity: number;
  unit_price_centimes: number;
  line_total_centimes: number;
  /** CDF or USD, from the order itself. Absent from older API builds. */
  currency?: string;
  notes: string | null;
  modifiers: { name: string; price_delta_centimes: number }[];
  /** A combo's dishes, as they were when ordered (audit G-125). */
  components?: { item_id: string | null; name: string; quantity: number }[];
};

export type OrderDetail = OrderSummary & {
  items: OrderLine[];
  /** For the printed kitchen ticket. Absent from older API builds. */
  restaurant_name?: string;
  branch_name?: string;
  subtotal_centimes: number;
  /** CDF or USD, from the order itself. Absent from older API builds. */
  currency?: string;
  delivery_fee_centimes: number;
  /** The restaurant's own note; internal. */
  cancellation_reason: string | null;
  cancellation_code: string | null;
  /** What the customer was told, translated. */
  cancellation_message: string | null;
  /** The neighbourhood, never the doorstep. */
  delivery_area: string | null;
  /** "pickup": the customer collects it at the counter (audit G-131). */
  fulfilment?: "delivery" | "pickup";
  small_order_fee_centimes?: number;
  /** Busy-time delivery fee the customer paid (tracker G-124). */
  busy_fee_centimes?: number;
  /** VAT kept with the order: added on top, or already in the prices (audit G-115). */
  tax?: OrderTax;
  /** What was taken off after the order was placed (audit G-131). */
  adjustments?: OrderAdjustment[];
  adjusted_centimes?: number;
  /** Whether items can still be taken off (before the driver collects). */
  adjustable?: boolean;
  /** The lines, by id, for taking something off. */
  item_lines?: { id: string; name: string; quantity: number }[];
  /** The driver could not hand it over; operations are dealing with it. */
  delivery_failed?: boolean;
  /** The discount and who pays it (QA R3). */
  discount?: OrderDiscount;
  /** Refunds and credits settled on this order's disputes (QA D10). */
  refunds?: OrderRefund[];
  /** Disputes on this order, so notes go on an open one (QA D11). */
  disputes?: OrderDispute[];
};

/** The parts of an order's discount and who pays them (QA R3). */
export type OrderDiscount = {
  total_centimes: number;
  /** The restaurant's own offer: the restaurant pays it. */
  offer_centimes: number;
  code_centimes: number;
  /** Points the customer spent: TastyLife pays them. */
  points_centimes: number;
  restaurant_pays_centimes: number;
  tastylife_pays_centimes: number;
};

/** Money settled on a dispute about the order (QA D10). */
export type OrderRefund = {
  dispute_id: string;
  /** refund_customer or credit_customer_points: to the customer; credit_restaurant: to you. */
  resolution_code: string;
  amount_centimes: number;
  currency: string;
  route: "points" | "mobile_money" | "support_pays" | null;
  /** Taken off your next statement; null when not known (an older automatic one). */
  charged_to_restaurant: boolean | null;
  agreed_at: string | null;
  expected_by: string | null;
};

export type OrderDispute = {
  id: string;
  opened_by_party: "customer" | "restaurant";
  reason_code: string;
  reason: string | null;
  description: string | null;
  status: "open" | "investigating" | "resolved" | "rejected";
  resolution_code: string | null;
  resolution_amount_minor: number | null;
  created_at: string | null;
};

export type OrderTax = {
  tax_centimes: number;
  rate_basis_points: number | null;
  inclusive: boolean;
  label: string | null;
};

export type OrderAdjustment = {
  id: string;
  item: string;
  quantity: number;
  reason: string;
  amount_centimes: number;
  tax_centimes: number;
  /** "due": paid online and owed back; "none": the customer pays less in cash. */
  refund_status: "none" | "due";
  refund_centimes: number;
  created_at: string | null;
};

/** Busy mode: extra preparation minutes until a time (audit G-131). */
export type Busy = { extra_minutes: number; until: string | null };

/** The owner's setup checklist (audit G-120). */
export type SetupStep = {
  key: "profile" | "branch" | "hours" | "menu" | "compliance";
  done: boolean;
  /** On the menu step: how many dishes the restaurant has (staging report, S9). */
  count?: number;
};

export type Setup = {
  id: string;
  name: string;
  status: string;
  description: string | null;
  cuisine: string | null;
  ready: boolean;
  submitted_at: string | null;
  steps: SetupStep[];
  /** The first branch as the application described it, until one is added (staging report, finding 9). */
  from_application?: { name: string; address: string; city: string; branch_count: number } | null;
};

type ApiMenu = ResponseData<"owner.menu.index">;
type ApiMenuCategory = ApiMenu["categories"][number];
type ApiMenuItem = ApiMenuCategory["items"][number];

export type ModifierGroup = ApiMenuItem["modifier_groups"][number];
export type Modifier = ModifierGroup["modifiers"][number];

/** The document types the photo address as always empty, and the state as any text. */
export type MenuItem = Corrected<
  ApiMenuItem,
  { image_url: string | null; availability: "available" | "out_of_stock_until_open" | "hidden" }
>;

export type MenuCategory = Corrected<ApiMenuCategory, { items: MenuItem[] }>;

export type Menu = Corrected<ApiMenu, { categories: MenuCategory[] }>;

type ApiHours = ResponseData<"owner.branches.hours">;

export type OpeningHour = ApiHours["hours"][number];

/** A closure's reason may be empty, and `active` is true or false (the document says text). */
export type Closure = Corrected<ApiHours["closures"][number], { reason: string | null; active: boolean }>;

export type Hours = Omit<
  Corrected<ApiHours, { closures: Closure[] }>,
  "busy" | "preparation_minutes" | "pause" | "busy_choices" | "pause_choices" | "special_days" | "auto_accept"
> & {
  /** Busy mode, when switched on (audit G-131), with its countdown (restaurant ops). */
  busy?: (Busy & Partial<BusyState>) | null;
  preparation_minutes?: number;
  /** A pause from the busy controls (restaurant ops, item 2). */
  pause?: PauseState | null;
  busy_choices?: number[];
  pause_choices?: number[];
  /** Dates with other hours (restaurant ops, item 1). */
  special_days?: SpecialDay[];
  /** Automatic acceptance (restaurant ops, item 3). */
  auto_accept?: AutoAccept;
};

/**
 * Revenue is francs only; other currencies are apart in `revenue_by_currency`
 * (audit NF-127), a map the document types as text.
 */
export type Report = Corrected<ResponseData<"owner.branches.reports">, { revenue_by_currency: Record<string, number> }>;

/** A member of staff, with the branches they may work at (audit NF-125). */
export type StaffMember = Corrected<ResponseItem<"owner.staff.index">, { id: string }> & {
  // Added Dec 2026 (Resend on the Staff page); not yet in the exported API document.
  signed_in: boolean;
  last_active_at: string | null;
};

/** 0 = Monday, the same numbering as the API (branch_hours.weekday). */
export const WEEKDAYS = [
  "Monday",
  "Tuesday",
  "Wednesday",
  "Thursday",
  "Friday",
  "Saturday",
  "Sunday",
];

/** GET /owner/orders/{order}/detail: the redesigned order page's extra facts. */
export type OrderPageDetail = {
  restaurant_money: {
    subtotal_centimes: number;
    restaurant_offers_centimes: number;
    fee_centimes: number;
    fee_percent: number | null;
    receives_centimes: number;
  };
  timeline: { status: string; at: string | null; by: string | null }[];
  driver: { photo_url: string | null; rating: number | null; rating_count: number; pickup_code: string | null } | null;
  approach: {
    driver: { lat: number; lng: number; fresh: boolean } | null;
    branch: { lat: number; lng: number } | null;
  } | null;
  support: { phone: string | null; whatsapp: string | null; email: string | null };
  customer_orders_here: number;
};

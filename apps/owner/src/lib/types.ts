import type { Corrected, ResponseData, ResponseItem } from "@tastylife/types";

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
};

export type OrderSummary = {
  id: string;
  reference: string;
  status: string;
  status_label: string;
  placed_at: string | null;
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
  /** paid, awaiting_payment, cash_on_delivery or refund_required. */
  payment_state?: string;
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
};

export type OrderDetail = OrderSummary & {
  items: OrderLine[];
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

export type Hours = Corrected<ApiHours, { closures: Closure[] }>;

/**
 * Revenue is francs only; other currencies are apart in `revenue_by_currency`
 * (audit NF-127), a map the document types as text.
 */
export type Report = Corrected<ResponseData<"owner.branches.reports">, { revenue_by_currency: Record<string, number> }>;

/** A member of staff, with the branches they may work at (audit NF-125). */
export type StaffMember = Corrected<ResponseItem<"owner.staff.index">, { id: string }>;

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

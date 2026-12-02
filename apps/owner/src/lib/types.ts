/** What the Owner API returns. Field for field, so nothing is invented here. */

export type Restaurant = {
  id: string;
  name: string;
  slug: string;
  description: string | null;
  status: string;
  is_orderable: boolean;
  branches: Branch[];
};

export type Branch = {
  id: string;
  name: string;
  address: string;
  status: string;
  timezone: string;
  preparation_minutes: number;
  h3_cell: string;
  is_open: boolean;
  next_opening_at: string | null;
  live_order_count: number | null;
};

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

export type Modifier = {
  id: string;
  name: string;
  price_delta_centimes: number;
};

export type ModifierGroup = {
  id: string;
  name: string;
  required: boolean;
  min_select: number;
  max_select: number;
  modifiers: Modifier[];
};

export type MenuItem = {
  id: string;
  name: string;
  description: string | null;
  price_centimes: number;
  image_url: string | null;
  position: number;
  availability: "available" | "out_of_stock_until_open" | "hidden";
  availability_label: string;
  out_of_stock_until: string | null;
  is_orderable: boolean;
  stock_count: number | null;
  low_stock_threshold: number | null;
  is_low_stock: boolean;
  modifier_groups: ModifierGroup[];
};

export type MenuCategory = {
  id: string;
  name: string;
  position: number;
  items: MenuItem[];
};

export type Menu = {
  branch: { id: string; name: string };
  categories: MenuCategory[];
};

export type OpeningHour = {
  weekday: number;
  opens_at: string;
  closes_at: string;
};

export type Hours = {
  timezone: string;
  is_open: boolean;
  next_opening_at: string | null;
  hours: OpeningHour[];
  closures?: Closure[];
};

export type Closure = {
  id: string;
  reason: string | null;
  starts_at: string;
  ends_at: string | null;
  active: boolean;
};

export type Report = {
  scope: string;
  read_only: boolean;
  from: string;
  to: string;
  orders_placed: number;
  orders_delivered: number;
  orders_cancelled: number;
  /** Francs only (audit NF-127). */
  revenue_centimes: number;
  revenue_by_currency?: Record<string, number>;
  average_order_centimes: number;
  by_branch: { branch: string; orders: number; revenue_centimes: number }[];
  cancellations: { reason: string; count: number }[];
  /** One row per calendar day of the period, quiet days included. */
  daily?: { date: string; orders: number; delivered: number; revenue_centimes: number }[];
  /** Best sellers by quantity, delivered orders only. */
  top_items?: { name: string; quantity: number; revenue_centimes: number }[];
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

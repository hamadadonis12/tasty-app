/**
 * The lists that can be downloaded, and the filters each passes on
 * (tracker G-129). Kept free of Next.js imports for the tests.
 */
export const EXPORT_FILTERS = {
  orders: ["q", "status", "from", "to", "customer_id", "view", "zone", "restaurant", "payment", "separator", "contacts"],
  deliveries: ["stage", "stuck", "needs_help", "from", "to", "separator"],
  drivers: ["kyc_status", "availability", "search", "separator"],
  restaurants: ["status", "search", "separator"],
  customers: ["q", "status", "from", "to", "separator", "contacts"],
} as const;

/**
 * Lists that can carry customers' phone numbers and emails: left out unless
 * the download asks for them, and only for holders of this permission (NF-169).
 */
export const CONTACT_EXPORT_PERMISSION = "admin.customer.contact.export";

export function hasCustomerContacts(kind: ExportKind): boolean {
  return kind === "orders" || kind === "customers";
}

export type ExportKind = keyof typeof EXPORT_FILTERS;

export function isExportKind(value: string): value is ExportKind {
  return Object.hasOwn(EXPORT_FILTERS, value);
}

/** Orders and deliveries must be asked for a period of at most this many days. */
export const EXPORT_MAX_DAYS = 92;

export function needsPeriod(kind: ExportKind): boolean {
  return kind === "orders" || kind === "deliveries";
}

/** The last thirty days, ending today, as YYYY-MM-DD in Kinshasa. */
export function lastThirtyDays(now: Date = new Date()): { from: string; to: string } {
  const day = (d: Date) => new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Kinshasa" }).format(d);
  const from = new Date(now.getTime() - 29 * 24 * 60 * 60 * 1000);
  return { from: day(from), to: day(now) };
}

import { formatFrancs, toCentimes } from "./price-input";
import type { Offer, OfferKind, OfferScope, OfferSlot } from "./portal-types";

/**
 * The offer form (restaurant portal, "Offers"): what the owner types, and
 * the request the API takes. Amounts are typed in francs or dollars and sent
 * in centimes; a percentage is typed as 15 or 12.5 and sent in hundredths of
 * a percent (1500, 1250). Dates are typed on the branch's clock and sent
 * without an offset: the API reads them on the branch's clock.
 */
export type OfferDraft = {
  name: string;
  kind: OfferKind;
  percent_bps?: number | null;
  amount_minor?: number | null;
  max_discount_minor?: number | null;
  buy_quantity?: number | null;
  get_quantity?: number | null;
  scope: OfferScope;
  target_ids: string[];
  min_subtotal_minor: number | null;
  schedule: OfferSlot[] | null;
  starts_at: string | null;
  ends_at: string | null;
  max_uses_total: number | null;
  max_uses_per_customer: number | null;
  applies_to: "branch" | "restaurant";
};

/** The form's fields, all as typed. */
export type OfferFields = {
  name: string;
  kind: OfferKind;
  percent: string;
  amount: string;
  maxDiscount: string;
  buy: string;
  get: string;
  scope: OfferScope;
  targets: string[];
  minimum: string;
  happyHours: boolean;
  days: number[];
  from: string;
  to: string;
  startsAt: string;
  endsAt: string;
  maxUses: string;
  maxPerCustomer: string;
  appliesTo: "branch" | "restaurant";
};

export const EMPTY_FIELDS: OfferFields = {
  name: "",
  kind: "percent",
  percent: "",
  amount: "",
  maxDiscount: "",
  buy: "1",
  get: "1",
  scope: "menu",
  targets: [],
  minimum: "",
  happyHours: false,
  days: [1, 2, 3, 4, 5],
  from: "14:00",
  to: "17:00",
  startsAt: "",
  endsAt: "",
  maxUses: "",
  maxPerCustomer: "",
  appliesTo: "branch",
};

const whole = (value: string): number | null => {
  const clean = value.trim();
  return /^\d{1,7}$/.test(clean) ? Number(clean) : null;
};

/** "15" or "12,5" percent as hundredths of a percent. */
export function toBasisPoints(value: string): number | null {
  const clean = value.trim().replace(",", ".");
  if (!/^\d{1,3}(\.\d{1,2})?$/.test(clean)) return null;
  return Math.round(Number(clean) * 100);
}

/** The request for the API. Fields that do not belong to the kind are left out. */
export function draftFrom(fields: OfferFields): OfferDraft {
  const optionalMoney = (value: string) => (value.trim() === "" ? null : toCentimes(value));
  const slot: OfferSlot = { days: [...fields.days].sort((a, b) => a - b), from: fields.from, to: fields.to };

  return {
    name: fields.name.trim(),
    kind: fields.kind,
    ...(fields.kind === "percent"
      ? { percent_bps: toBasisPoints(fields.percent), max_discount_minor: optionalMoney(fields.maxDiscount) }
      : {}),
    ...(fields.kind === "fixed" ? { amount_minor: toCentimes(fields.amount) } : {}),
    ...(fields.kind === "buy_x_get_y" ? { buy_quantity: whole(fields.buy), get_quantity: whole(fields.get) } : {}),
    // Free delivery is on the whole order.
    scope: fields.kind === "free_delivery" ? "menu" : fields.scope,
    target_ids: fields.kind === "free_delivery" || fields.scope === "menu" ? [] : fields.targets,
    min_subtotal_minor: optionalMoney(fields.minimum),
    schedule: fields.happyHours ? [slot] : null,
    starts_at: fields.startsAt.trim() === "" ? null : fields.startsAt,
    ends_at: fields.endsAt.trim() === "" ? null : fields.endsAt,
    max_uses_total: whole(fields.maxUses),
    max_uses_per_customer: whole(fields.maxPerCustomer),
    applies_to: fields.appliesTo,
  };
}

/** "2026-12-20T18:00:00+02:00" as typed in a datetime field on that clock: "2026-12-20T18:00". */
function localInput(iso: string | null): string {
  return iso ? iso.slice(0, 16) : "";
}

/** A saved offer back into the form, for changing it. */
export function fieldsFrom(offer: Offer): OfferFields {
  const slot = offer.schedule[0];
  const money = (minor: number | null) => (minor === null || minor === 0 ? "" : formatFrancs(minor).replace(/\s/g, ""));

  return {
    name: offer.name,
    kind: offer.kind,
    percent: offer.percent_bps > 0 ? String(offer.percent_bps / 100) : "",
    amount: money(offer.amount_minor),
    maxDiscount: money(offer.max_discount_minor),
    buy: String(offer.buy_quantity || 1),
    get: String(offer.get_quantity || 1),
    scope: offer.scope,
    targets: offer.targets.map((t) => t.id),
    minimum: money(offer.min_subtotal_minor),
    happyHours: slot !== undefined,
    days: slot?.days ?? EMPTY_FIELDS.days,
    from: slot?.from ?? EMPTY_FIELDS.from,
    to: slot?.to ?? EMPTY_FIELDS.to,
    startsAt: localInput(offer.starts_at),
    endsAt: localInput(offer.ends_at),
    maxUses: offer.max_uses_total === null ? "" : String(offer.max_uses_total),
    maxPerCustomer: offer.max_uses_per_customer === null ? "" : String(offer.max_uses_per_customer),
    appliesTo: offer.branch === null ? "restaurant" : "branch",
  };
}

/** Which state buttons an offer shows. */
export function offerActions(offer: Pick<Offer, "state">): ("paused" | "active" | "stopped")[] {
  switch (offer.state) {
    case "active":
      return ["paused", "stopped"];
    case "paused":
      return ["active", "stopped"];
    case "scheduled":
      return ["stopped"];
    default:
      return [];
  }
}

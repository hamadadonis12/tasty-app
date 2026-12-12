/**
 * Restaurant KYC as the console reads it (close-out A5). Hand-written beside
 * the generated API types, like driver-terms-types.ts.
 */
export type DocumentType = "rccm" | "id_nat" | "nif" | "owner_id" | "health_permit";

export const EXPIRING_TYPES: DocumentType[] = ["owner_id", "health_permit"];

export type KycDocument = {
  id: string;
  type: DocumentType;
  status: "pending" | "approved" | "rejected" | "superseded";
  reference: string | null;
  expires_on: string | null;
  uploaded_at: string | null;
  reviewed_at: string | null;
  review_note: string | null;
  file_available: boolean;
  days_left?: number | null;
  restaurant?: { id: string | null; name: string | null };
};

export type DocumentSlot = {
  type: DocumentType;
  required: boolean;
  state: "missing" | "pending" | "approved" | "rejected" | "expired";
  approved: KycDocument | null;
  pending: KycDocument | null;
  rejected: KycDocument | null;
};

export type Contract = {
  id: string;
  version: string;
  title: string;
  body?: string;
  commission_bps: number;
  payout_terms: string;
  language: string;
  restaurant_id: string | null;
  restaurant_name: string | null;
  status: "draft" | "published";
  published_at: string | null;
  created_at: string | null;
  acceptances?: number;
};

export type RestaurantPayoutAccount = {
  id: string;
  method: "mobile_money" | "bank";
  network: string | null;
  /** Masked. The full number is only in `details`, on the account page. */
  label: string;
  status: "pending" | "verified" | "rejected" | "withdrawn";
  state: "in_use" | "verified_waiting" | "superseded" | "pending" | "rejected" | "withdrawn";
  submitted_at: string;
  verified_at: string | null;
  usable_from: string;
  rejected_at: string | null;
  rejection_reason: string | null;
  restaurant?: { id: string | null; name: string | null };
  details?: Record<string, string>;
};

export type RestaurantCompliance = {
  restaurant: { id: string; name: string };
  ready: boolean;
  missing: ("documents" | "contract" | "payout_account")[];
  documents: DocumentSlot[];
  contract: {
    in_force: Contract | null;
    must_accept: boolean;
    accepted_at: string | null;
    last_accepted_version: string | null;
  };
  payout_account: { verified: boolean; in_use: RestaurantPayoutAccount | null; waiting: RestaurantPayoutAccount | null };
  history: KycDocument[];
  payout_history: RestaurantPayoutAccount[];
};

/** "1500" basis points as "15 %". */
export function percent(bps: number): string {
  const value = bps / 100;
  return `${Number.isInteger(value) ? value : value.toFixed(2)} %`;
}

/** "15" or "12,5" typed as a percentage, as basis points; null when it is not one. */
export function basisPoints(raw: string): number | null {
  const clean = raw.replace(/\s|%/g, "").replace(",", ".");
  if (!/^\d{1,3}(\.\d{1,2})?$/.test(clean)) return null;
  const bps = Math.round(Number(clean) * 100);
  return bps <= 10_000 ? bps : null;
}

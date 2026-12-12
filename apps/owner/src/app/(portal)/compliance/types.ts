/**
 * What GET /owner/restaurants/{id}/compliance returns (close-out A5).
 * Payout numbers only ever arrive masked.
 */
export type DocumentType = "rccm" | "id_nat" | "nif" | "owner_id" | "health_permit";

export type ComplianceDocument = {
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
};

export type DocumentSlot = {
  type: DocumentType;
  required: boolean;
  expiring: boolean;
  state: "missing" | "pending" | "approved" | "rejected" | "expired";
  approved: ComplianceDocument | null;
  pending: ComplianceDocument | null;
  rejected: ComplianceDocument | null;
};

export type Contract = {
  id: string;
  version: string;
  title: string;
  body: string;
  commission_bps: number;
  payout_terms: string;
  published_at: string | null;
};

export type PayoutAccount = {
  id: string;
  method: "mobile_money" | "bank";
  network: string | null;
  label: string;
  status: string;
  state: "pending" | "verified_waiting" | "in_use" | "superseded" | "rejected" | "withdrawn";
  submitted_at: string;
  usable_from: string;
  rejection_reason: string | null;
};

export type Compliance = {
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
  payout_account: {
    verified: boolean;
    in_use: PayoutAccount | null;
    waiting: PayoutAccount | null;
    rejected: PayoutAccount | null;
    networks: { code: string; name: string }[];
    hold_hours: number;
  };
};

/** "1500" basis points as "15 %". */
export function percent(bps: number): string {
  const value = bps / 100;
  return `${Number.isInteger(value) ? value : value.toFixed(2)} %`;
}

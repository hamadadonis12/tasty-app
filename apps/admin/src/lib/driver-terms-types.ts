/**
 * The driver agreement and payout accounts as the console reads them
 * (tracker G-121). Hand-written beside the generated API types, like
 * operations-types.ts: these endpoints answer plain arrays.
 */
export type AgreementVersion = {
  id: string;
  version: string;
  title: string;
  body: string;
  language: string;
  status: "draft" | "in_force" | "superseded";
  published_at: string | null;
  created_at: string | null;
  accepted_count?: number;
};

export type PayoutAccountState = "in_use" | "verified_waiting" | "superseded" | "pending" | "rejected" | "withdrawn";

export type PayoutAccount = {
  id: string;
  method: "mobile_money" | "bank";
  network: string | null;
  /** Masked: "M-Pesa ••• 4521". The full number is only in `details`, on the account page. */
  label: string;
  status: "pending" | "verified" | "rejected" | "withdrawn";
  state: PayoutAccountState;
  submitted_at: string;
  verified_at: string | null;
  usable_from: string;
  rejected_at: string | null;
  rejection_reason: string | null;
  driver?: { id: string | null; name: string | null };
  /** Only from GET /admin/drivers/payout-accounts/{id}, which is audited. */
  details?: Record<string, string>;
};

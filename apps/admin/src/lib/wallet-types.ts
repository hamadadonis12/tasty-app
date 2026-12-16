/**
 * The customer wallet in the console (docs/ops/wallet.md): what the API's
 * admin/wallet endpoints answer.
 */
export type WalletSettings = {
  enabled: boolean;
  topups_enabled: boolean;
  transfers_enabled: boolean;
  pay_with_wallet_enabled: boolean;
  currency: string;
  max_balance_centimes: number;
  topup: { min_centimes: number; max_centimes: number; daily_max_centimes: number };
  transfer: {
    min_centimes: number;
    max_centimes: number;
    daily_max_centimes: number;
    monthly_max_centimes: number;
    daily_count: number;
    daily_recipients: number;
    hourly_count: number;
    min_account_age_days: number;
    review_above_centimes: number;
    confirm_minutes: number;
    confirm_attempts: number;
  };
  adjustment_max_centimes: number;
};

export type WalletSettingsPage = { settings: WalletSettings; licence_notice: string; money_held: boolean };

export type WalletPerson = { id: string; name: string | null } | null;

export type WalletTransfer = {
  id: string;
  status: "awaiting_confirmation" | "completed" | "cancelled" | "expired" | "reversed";
  direction: "sent" | "received" | null;
  amount_centimes: number;
  currency: string;
  note: string | null;
  sender: WalletPerson;
  recipient: WalletPerson;
  device: string | null;
  created_at: string | null;
  confirmed_at: string | null;
  reversed_at: string | null;
  reversal_reason: string | null;
};

export type WalletLine = {
  id: string;
  kind: "topup" | "payment" | "refund" | "sent" | "received" | "reversal" | "adjustment";
  amount_centimes: number;
  balance_after_centimes: number;
  currency: string;
  order: { id: string; reference: string | null; restaurant_name: string | null } | null;
  transfer: { id: string; note: string | null; other_person?: { name?: string; customer_id?: string } | null } | null;
  reason: string | null;
  method: string | null;
  created_at: string | null;
};

export type CustomerWallet = {
  customer: { id: string; name: string };
  balance_centimes: number;
  currency: string;
  entries: { data: WalletLine[]; total: number };
  transfers: WalletTransfer[];
};

export type WalletReport = {
  from: string;
  to: string;
  held: { currency: string; customer_money_held_centimes: number; customers_with_money: number }[];
  platform_accounts: { account: "topups" | "orders" | "adjustments"; currency: string; balance_centimes: number }[];
  flows: { type: "topup" | "order_payment" | "order_refund" | "transfer" | "transfer_reversal" | "adjustment"; currency: string; count: number; total_centimes: number }[];
  transfers_reversed: number;
  ledger_problems: string[];
};

/** Amounts are typed in francs on the forms and sent in centimes. */
export function toCentimes(value: string): number | null {
  const cleaned = value.replace(/[\s ]/g, "").replace(",", ".");
  if (!/^-?\d+(\.\d{1,2})?$/.test(cleaned)) return null;
  return Math.round(Number(cleaned) * 100);
}

export const WALLET_SWITCHES = ["enabled", "topups_enabled", "transfers_enabled", "pay_with_wallet_enabled"] as const;

/** The limits on the settings page, in francs (amounts) or plain numbers. */
export const WALLET_LIMITS = [
  { key: "max_balance_centimes", money: true },
  { key: "topup.min_centimes", money: true },
  { key: "topup.max_centimes", money: true },
  { key: "topup.daily_max_centimes", money: true },
  { key: "transfer.min_centimes", money: true },
  { key: "transfer.max_centimes", money: true },
  { key: "transfer.daily_max_centimes", money: true },
  { key: "transfer.monthly_max_centimes", money: true },
  { key: "transfer.daily_count", money: false },
  { key: "transfer.daily_recipients", money: false },
  { key: "transfer.hourly_count", money: false },
  { key: "transfer.min_account_age_days", money: false },
  { key: "transfer.review_above_centimes", money: true },
  { key: "transfer.confirm_minutes", money: false },
  { key: "transfer.confirm_attempts", money: false },
  { key: "adjustment_max_centimes", money: true },
] as const;

export type WalletLimitKey = (typeof WALLET_LIMITS)[number]["key"];

export function limitValue(settings: WalletSettings, key: string): number {
  const value = key.split(".").reduce<unknown>((at, part) => (at && typeof at === "object" ? (at as Record<string, unknown>)[part] : undefined), settings);
  return typeof value === "number" ? value : 0;
}

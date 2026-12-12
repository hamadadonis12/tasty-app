/**
 * The branch's POS connection, as GET /owner/branches/{branch}/integration
 * answers it (docs/integrations/pos-api.md).
 */
export type PosKey = {
  id: string;
  name: string;
  prefix: string;
  last_four: string;
  active: boolean;
  last_used_at: string | null;
  expires_at: string | null;
  revoked_at: string | null;
};

export type PosDelivery = {
  id: string;
  event_id: string;
  event_type: string;
  status: "pending" | "succeeded" | "failed" | "dead";
  attempts: number;
  response_code: number | null;
  error: string | null;
  duration_ms: number | null;
  next_attempt_at: string | null;
  delivered_at: string | null;
  created_at: string | null;
};

export type PosHealth = {
  succeeded: number;
  failed: number;
  dead: number;
  pending: number;
  failure_rate: number;
  last_success_at: string | null;
  last_failure_at: string | null;
  address_switched_off: boolean;
  disabled_reason: string | null;
};

export type PosConnection = {
  id: string;
  location_id: string;
  environment: "production" | "sandbox";
  status: "pending" | "active" | "disabled" | "removed";
  auto_accept: boolean;
  provider: { id: string; name: string; active: boolean } | null;
  branch: { id: string; name: string; restaurant: string } | null;
  store_status: string | null;
  enabled_at: string | null;
  disabled_reason: string | null;
  webhook: { url: string; event_types: string[]; active: boolean; disabled_reason: string | null } | null;
  keys: PosKey[];
  health: PosHealth;
  deliveries?: PosDelivery[];
};

export type PosIntegration = {
  connection: PosConnection | null;
  event_types: string[];
  webhooks_enabled: boolean;
  docs_url: string;
};

/** The kitchen screen's fallback: which new orders need a person. */
export type PosAttention = {
  connected: boolean;
  provider: string | null;
  status: string | null;
  auto_accept: boolean;
  healthy: boolean;
  problem: null | "webhooks_off" | "no_address" | "address_off" | "orders_not_sent" | "failing";
  orders: { id: string; reason: "pos_unreachable" | "not_delivered" | "not_accepted" }[];
};

/**
 * Which waiting orders the kitchen should be rung for. Without a POS, every
 * new one; with a working POS, only those the POS did not take
 * (docs/integrations/pos-api.md, "When the POS is down").
 */
export function ordersToRing<T extends { id: string }>(orders: T[], attention: PosAttention | null): T[] {
  if (attention === null || !attention.connected) return orders;
  const needed = new Set(attention.orders.map((o) => o.id));
  return orders.filter((o) => needed.has(o.id));
}

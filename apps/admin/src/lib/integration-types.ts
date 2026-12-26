/** POS integrations as the admin API answers them (docs/integrations/pos-api.md). */
export type PosDelivery = {
  id: string;
  event_id: string;
  event_type: string;
  order_reference?: string | null;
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
  average_ms?: number | null;
  retried_ok?: number;
};

export type PosConnection = {
  id: string;
  location_id: string;
  environment: "production" | "sandbox";
  status: "pending" | "active" | "disabled" | "removed";
  auto_accept: boolean;
  external_location_id: string | null;
  provider: { id: string; name: string; active: boolean } | null;
  branch: { id: string; name: string; restaurant: string; restaurant_id?: string | null } | null;
  siblings?: { id: string; branch: string }[];
  max_attempts?: number;
  store_status: string | null;
  enabled_at: string | null;
  disabled_at: string | null;
  disabled_reason: string | null;
  created_at: string | null;
  webhook: { url: string; event_types: string[]; active: boolean; disabled_reason: string | null } | null;
  keys: { id: string; name: string; prefix: string; last_four: string; active: boolean; last_used_at: string | null }[];
  health: PosHealth;
  deliveries?: PosDelivery[];
  menu_imports?: { id: string; status: string; dry_run: boolean; summary: Record<string, number | boolean> | null; errors: Record<string, string[]> | null; created_at: string | null }[];
};

export type PosProvider = { id: string; name: string; active: boolean; connections: number; failure_rate: number };

export type Integrations = {
  providers: PosProvider[];
  connections: PosConnection[];
  event_types: string[];
  branches: { id: string; name: string; restaurant: string }[];
  webhooks_enabled: boolean;
};

export type SandboxCredentials = {
  location_id: string;
  api_key: string;
  webhook_secret: string | null;
  base_url: string;
  postman_environment: Record<string, unknown>;
};

/** "12.5 %" for a share between 0 and 1. */
export function percent(share: number): string {
  return `${Math.round(share * 1000) / 10} %`;
}

/**
 * Trust and safety on the risk page (enterprise gaps B4). See
 * TrustSafetyController in the API: the rules editor, the automatic
 * decisions, and blocks of a phone or a number.
 */
export type RiskAction = "allow" | "step_up" | "hold" | "block";
export type VelocityKind = "orders" | "cancellations" | "failed_payments" | "signups" | "otp_requests";
export type VelocityScope = "device" | "ip" | "phone";
export type PromoKind = "discount_code" | "first_order" | "referral";

export type VelocityRule = { enabled: boolean; max: number; window_minutes: number; action: RiskAction };

export type TrustRules = {
  velocity: Record<VelocityKind, Record<VelocityScope, VelocityRule>>;
  promo_limits: Record<PromoKind, { enabled: boolean; accounts_per_device: number; accounts_per_phone: number; accounts_per_payment: number }>;
  app_integrity: { enabled: boolean; failed_action: RiskAction; missing_action: RiskAction; max_age_minutes: number };
  mock_location: { enabled: boolean; count: number; window_minutes: number };
  velocity_actions: Record<VelocityKind, RiskAction[]>;
  integrity_providers: { play_integrity: boolean; app_attest: boolean; device_check: boolean };
  integrity_configured: boolean;
};

export type RiskDecision = {
  id: string;
  checkpoint: "checkout" | "signup" | "otp_request" | "sign_in";
  rule: string;
  action: RiskAction;
  outcome: string | null;
  details: { count?: number; max?: number; window_minutes?: number; reasons?: string[]; device?: string; label?: string } | null;
  at: string;
};

export type RiskBlock = {
  id: string;
  type: "device" | "phone";
  label: string;
  reason: string;
  created_at: string | null;
  expires_at: string | null;
  lifted_at: string | null;
  live: boolean;
};

export const VELOCITY_KINDS: VelocityKind[] = ["orders", "cancellations", "failed_payments", "signups", "otp_requests"];
export const VELOCITY_SCOPES: VelocityScope[] = ["device", "ip", "phone"];
export const PROMO_KINDS: PromoKind[] = ["discount_code", "first_order", "referral"];
export const RISK_ACTIONS: RiskAction[] = ["allow", "step_up", "hold", "block"];

const ACTIONS = new Set<string>(RISK_ACTIONS);

function whole(form: FormData, name: string): number | undefined {
  const raw = String(form.get(name) ?? "").trim();
  if (raw === "") return undefined;
  const value = Number(raw);
  return Number.isInteger(value) && value >= 0 ? value : undefined;
}

function action(form: FormData, name: string): RiskAction | undefined {
  const raw = String(form.get(name) ?? "");
  return ACTIONS.has(raw) ? (raw as RiskAction) : undefined;
}

/**
 * The rules editor form as the API takes it. A box left empty is left out,
 * so the saved value stays; a checkbox not ticked is "off". The API checks
 * the numbers and which actions each rule may take.
 */
export function trustRulesBody(form: FormData): Record<string, unknown> {
  const on = (name: string) => form.get(name) === "on";

  const velocity: Record<string, Record<string, Record<string, unknown>>> = {};
  for (const kind of VELOCITY_KINDS) {
    velocity[kind] = {};
    for (const scope of VELOCITY_SCOPES) {
      const prefix = `velocity.${kind}.${scope}`;
      velocity[kind][scope] = {
        enabled: on(`${prefix}.enabled`),
        max: whole(form, `${prefix}.max`),
        window_minutes: whole(form, `${prefix}.window_minutes`),
        action: action(form, `${prefix}.action`),
      };
    }
  }

  const promo: Record<string, Record<string, unknown>> = {};
  for (const kind of PROMO_KINDS) {
    promo[kind] = {
      enabled: on(`promo_limits.${kind}.enabled`),
      accounts_per_device: whole(form, `promo_limits.${kind}.accounts_per_device`),
      accounts_per_phone: whole(form, `promo_limits.${kind}.accounts_per_phone`),
      accounts_per_payment: whole(form, `promo_limits.${kind}.accounts_per_payment`),
    };
  }

  return {
    velocity,
    promo_limits: promo,
    app_integrity: {
      enabled: on("app_integrity.enabled"),
      failed_action: action(form, "app_integrity.failed_action"),
      missing_action: action(form, "app_integrity.missing_action"),
      max_age_minutes: whole(form, "app_integrity.max_age_minutes"),
    },
    mock_location: {
      enabled: on("mock_location.enabled"),
      count: whole(form, "mock_location.count"),
      window_minutes: whole(form, "mock_location.window_minutes"),
    },
  };
}

/** The rule name of a decision ("velocity.orders.device") as its translation keys. */
export function decisionRuleParts(rule: string): { kind: string; scope: string | null } {
  const parts = rule.split(".");
  if (parts[0] === "velocity" && parts.length === 3) return { kind: `velocity.${parts[1]}`, scope: parts[2] ?? null };
  return { kind: rule, scope: null };
}

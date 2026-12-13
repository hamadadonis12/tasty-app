import type { MessageKey } from "./i18n/messages";
import type { PushProblem, PushReason } from "./push-types";

/** The plain sentence for why a push did not reach a phone. */
export function reasonKey(reason: PushReason | null): MessageKey | null {
  return reason === null ? null : (`push.reason.${reason}` as MessageKey);
}

/** The plain sentence, and what to do, for each problem the Push health page finds. */
export function problemKey(problem: PushProblem): MessageKey {
  return `push.problem.${problem}` as MessageKey;
}

export const PROBLEMS: PushProblem[] = [
  "push_service_off",
  "api_fcm_missing",
  "service_never_heard",
  "service_silent",
  "service_not_reading",
  "fcm_missing",
  "apple_key_missing",
  "handover_failing",
  "outbox_backlog",
  "no_tokens",
  "switched_off",
];

export const REASONS: PushReason[] = [
  "not_configured",
  "apple_key_missing",
  "wrong_project",
  "token_invalid",
  "expired",
  "sign_in_failed",
  "not_allowed",
  "provider_unavailable",
  "apple_setup",
  "needs_push_service",
  "handover_failed",
  "other",
];

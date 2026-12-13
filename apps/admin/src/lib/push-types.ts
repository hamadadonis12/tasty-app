/**
 * What GET /admin/push-health answers (App\Application\Devices\PushHealth).
 * No secret is ever in it: only whether each provider is set up.
 */
export type PushProblem =
  | "push_service_off"
  | "api_fcm_missing"
  | "service_never_heard"
  | "service_silent"
  | "service_not_reading"
  | "fcm_missing"
  | "apple_key_missing"
  | "handover_failing"
  | "outbox_backlog"
  | "no_tokens"
  | "switched_off";

export type PushReason =
  | "not_configured"
  | "apple_key_missing"
  | "wrong_project"
  | "token_invalid"
  | "expired"
  | "sign_in_failed"
  | "not_allowed"
  | "provider_unavailable"
  | "apple_setup"
  | "needs_push_service"
  | "handover_failed"
  | "other";

export type PushResultRow = {
  notification_id: string;
  app: string | null;
  service: string;
  platform: string | null;
  status: "delivered" | "unregistered" | "failed" | "expired";
  reason: PushReason | null;
  error: string | null;
  attempts: number;
  at: string;
};

export type PushServiceStatus = {
  instance: string;
  started_at: string | null;
  reported_at: string | null;
  received_at: string;
  reading: boolean;
  silent: boolean;
  providers: {
    fcm: { configured: boolean; project_id: string | null };
    hms: { configured: boolean };
    apns: { configured: boolean; environment: "production" | "sandbox" };
    apns_voip: { configured: boolean };
  };
  counts: Partial<Record<"notifications" | "delivered" | "failed" | "unregistered" | "expired", number>>;
  last_notification_at: string | null;
  last_failure: { at: string; service: string; error: string; reason: PushReason | null } | null;
};

export type PushHealthReport = {
  ok: boolean;
  problems: PushProblem[];
  kafka: boolean;
  api_sender_configured: boolean;
  service: PushServiceStatus | null;
  phones: { app: string; platform: string; phones: number; with_token: number; without_token: number }[];
  handover_failures: { last_hour: number; last: { at: string; what: string; error: string } | null };
  outbox_waiting: number;
  recent: PushResultRow[];
};

export type TestPushAnswer = {
  notification_id: string;
  phones: number;
  phones_without_token: number;
  handed_over: boolean;
  error: string | null;
  reason: PushReason | null;
  results: PushResultRow[];
};

/** The state of the "Send a test notification" form. */
export type TestPushState = {
  ok: boolean;
  message: string;
  notificationId?: string;
  results?: PushResultRow[];
};

/** A ready-made campaign (GET /admin/marketing/templates). */
export type CampaignTemplate = {
  key: "cart_left" | "first_order" | "gone_quiet" | "birthday" | "lunchtime";
  name: string;
  type: "automated" | "recurring";
  trigger: string | null;
  trigger_delay: number | null;
  recurrence: string | null;
  send_time: string | null;
  time_zone: string | null;
  title_en: string;
  body_en: string;
  title_fr: string;
  body_fr: string;
  campaign: { id: string; status: string } | null;
};

/**
 * The backend's stable error vocabulary, and the error type built from it.
 *
 * Kept apart from the API client so it can be unit-tested: the client imports
 * `next/headers`, which only resolves inside a Next runtime, and a type this
 * central should not be untestable because of where it happens to live.
 */
export type ApiErrorCode =
  | "UNAUTHENTICATED"
  | "SESSION_EXPIRED"
  | "ACCOUNT_SUSPENDED"
  | "ACCOUNT_DELETED"
  | "FORBIDDEN"
  | "TWO_FACTOR_REQUIRED"
  // The admin console from a network address that is not allowed (docs/ops/admin-vpn.md).
  | "ADMIN_NETWORK_NOT_ALLOWED"
  | "NOT_FOUND"
  | "VALIDATION_FAILED"
  | "INVALID_STAGE_TRANSITION"
  | "BRANCH_NOT_ACCESSIBLE"
  | "RATE_LIMITED"
  | "SERVER_ERROR"
  | "NETWORK_UNAVAILABLE"
  | "UNKNOWN";

export class ApiError extends Error {
  // Written out rather than as constructor parameter properties: Node's
  // type-stripping test runner cannot parse those.
  readonly code: ApiErrorCode;
  readonly status: number;
  readonly details: Record<string, unknown>;

  constructor(
    code: ApiErrorCode,
    message: string,
    status: number,
    details: Record<string, unknown> = {},
  ) {
    super(message);
    this.name = "ApiError";
    this.code = code;
    this.status = status;
    this.details = details;
  }

  /** Field-level validation messages, for a form to show inline. */
  get fieldErrors(): Record<string, string[]> {
    const result: Record<string, string[]> = {};

    for (const [field, value] of Object.entries(this.details)) {
      // "missing" lists step codes ("branch", "hours") for a screen to
      // tick off, not sentences; the sentence is in another field (staging
      // report, finding 12).
      if (field === "missing") continue;
      if (Array.isArray(value)) {
        const messages = value.filter((m): m is string => typeof m === "string");
        if (messages.length > 0) result[field] = messages;
      }
    }

    return result;
  }

  /**
   * Whether signing in again would change anything.
   *
   * A permission refusal is not a session problem: sending somebody back to
   * the login page for one hides the real answer, which is that this account
   * is not allowed to do that.
   */
  get endsSession(): boolean {
    return (
      this.code === "UNAUTHENTICATED" ||
      this.code === "SESSION_EXPIRED" ||
      this.code === "ACCOUNT_SUSPENDED"
    );
  }
}

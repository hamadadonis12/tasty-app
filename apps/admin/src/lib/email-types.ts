/** One line of the "Emails sent" log (staging report, finding 1). */
export type SentEmail = {
  id: string;
  /** Masked: "d•••@example.cd". */
  to: string;
  kind: string;
  subject: string;
  status: "sent" | "not_delivered" | "not_sent" | "failed";
  mailer: string | null;
  error: string | null;
  created_at: string | null;
};

/** Whether this server delivers email at all. */
export type MailStatus = { mailer: string; delivers: boolean; warning: string | null };

export const EMAIL_STATUSES = ["sent", "not_delivered", "not_sent", "failed"] as const;

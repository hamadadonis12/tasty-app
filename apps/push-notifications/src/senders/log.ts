import type { Logger } from '../log.ts';
import type { PushMessage, SendOutcome, Sender } from './types.ts';

/**
 * Why a provider without keys sends nothing, in the words the API shows on
 * the admin Push health page. Every reason starts with "not_configured:",
 * which is what the API recognises.
 */
const MISSING: Record<string, string> = {
  fcm: 'FCM_CREDENTIALS is not set on the push service, so iPhone and Android notifications are not sent.',
  hms: 'HMS_APP_ID, HMS_CLIENT_ID and HMS_CLIENT_SECRET are not set on the push service, so Huawei notifications are not sent.',
  apns: 'APNS_KEY_PATH, APNS_KEY_ID and APNS_TEAM_ID are not set on the push service, so iPhone Live Activity updates are not sent.',
  apns_voip: 'APNS_VOIP_ENABLED or the Apple key is not set on the push service, so iPhone call rings are not sent.',
};

/**
 * Stands in for a provider whose keys are not set. The notification is
 * written to the log and reported FAILED with the reason "not_configured".
 *
 * It used to be reported delivered, so the rest of the chain could be tried
 * before Firebase was set up. That hid the real problem on staging: every
 * order notification and campaign counted as delivered while no phone got
 * anything. Now the result says plainly that nothing was sent and why, and
 * the API shows it on the Push health page. Not retried: waiting will not
 * add the keys. Tokens are not logged.
 */
export class LogSender implements Sender {
  readonly name: string;
  private readonly log: Logger;

  constructor(name: string, log: Logger) {
    this.name = name;
    this.log = log;
  }

  /** The reason this provider's results carry. */
  get reason(): string {
    return `not_configured: ${MISSING[this.name] ?? `${this.name} is not set up on the push service.`}`;
  }

  async send({ delivery }: PushMessage): Promise<SendOutcome> {
    this.log.warn('push not sent: provider not configured', {
      provider: this.name,
      device_id: delivery.device_id,
      title: delivery.title,
    });
    return { status: 'failed', error: this.reason };
  }
}

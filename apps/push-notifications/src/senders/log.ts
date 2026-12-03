import type { Logger } from '../log.ts';
import type { PushMessage, SendOutcome, Sender } from './types.ts';

/**
 * Stands in for a provider whose keys are not set: the notification is
 * written to the log and reported delivered, so the rest of the chain can be
 * tried before Firebase or Huawei are configured. Tokens are not logged.
 */
export class LogSender implements Sender {
  readonly name: string;
  private readonly log: Logger;

  constructor(name: string, log: Logger) {
    this.name = name;
    this.log = log;
  }

  async send({ delivery }: PushMessage): Promise<SendOutcome> {
    this.log.info('push not sent: provider not configured', {
      provider: this.name,
      device_id: delivery.device_id,
      title: delivery.title,
    });
    return { status: 'delivered', reference: 'log' };
  }
}

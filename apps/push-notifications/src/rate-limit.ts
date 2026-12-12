import type { PushService } from './contract.ts';
import type { PushMessage, SendOutcome, Sender } from './senders/types.ts';

/**
 * A limit on how many pushes leave per second, per provider (close-out:
 * marketing and push).
 *
 * A campaign to every customer arrives as thousands of messages in a few
 * minutes. Firebase and Huawei both throttle a project that sends too fast
 * (HTTP 429), and a throttled send only comes back later as a retry. So each
 * provider gets a steady budget (PUSH_MAX_PER_SECOND): a token bucket that
 * refills continuously, allows a short burst of one second's worth, and
 * makes a send wait for its turn instead of failing.
 *
 * Calls and delivery offers are urgent: they never wait behind a campaign.
 */
export class TokenBucket {
  private tokens: number;
  private last: number;
  private readonly perSecond: number;
  private readonly now: () => number;
  private readonly sleep: (ms: number) => Promise<void>;

  constructor(perSecond: number, now: () => number = Date.now, sleep: (ms: number) => Promise<void> = (ms) => new Promise((r) => setTimeout(r, ms))) {
    this.perSecond = perSecond;
    this.tokens = perSecond;
    this.now = now;
    this.last = now();
    this.sleep = sleep;
  }

  /** Waits until one send may go. */
  async take(): Promise<void> {
    for (;;) {
      const now = this.now();
      this.tokens = Math.min(this.perSecond, this.tokens + ((now - this.last) / 1000) * this.perSecond);
      this.last = now;
      if (this.tokens >= 1) {
        this.tokens -= 1;
        return;
      }
      await this.sleep(Math.ceil(((1 - this.tokens) / this.perSecond) * 1000));
    }
  }
}

const URGENT = new Set(['offer.created', 'call.incoming', 'call.ended']);

/** Wraps a sender so that it keeps to its bucket. A limit of 0 means none. */
export function rateLimited(sender: Sender, perSecond: number, bucket: TokenBucket = new TokenBucket(perSecond)): Sender {
  if (!(perSecond > 0)) return sender;

  return {
    name: sender.name,
    async send(push: PushMessage): Promise<SendOutcome> {
      if (!URGENT.has(push.data.type ?? '')) await bucket.take();
      return sender.send(push);
    },
  };
}

/** Every provider's sender behind its own bucket. */
export function limitAll<T extends Partial<Record<PushService, Sender>>>(senders: T, perSecond: number): T {
  const out: Partial<Record<PushService, Sender>> = {};
  for (const [service, sender] of Object.entries(senders) as [PushService, Sender | undefined][]) {
    if (sender) out[service] = service === 'apns' || service === 'apns_voip' ? sender : rateLimited(sender, perSecond);
  }
  return out as T;
}

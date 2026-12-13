<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Devices\PushMonitor;
use App\Application\Notifications\LiveActivities;
use App\Domain\Providers\PushGateway;
use App\Models\LiveActivityToken;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends an order's current state to its iPhone Live Activities.
 *
 * Read when the job runs, not when it was queued: two changes in quick
 * succession both send the latest state, never an older one after a newer.
 * One message per language, through the push gateway, with one delivery per
 * card (service "apns"). When the order has ended the message closes the
 * cards ("end", dismissed after a quarter of an hour) and the tokens are
 * forgotten.
 */
final class SendLiveActivityUpdate implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [5, 30];

    /** How long a finished order's card stays on the lock screen. */
    public const DISMISS_AFTER_MINUTES = 15;

    public function __construct(public readonly int $orderId) {}

    public function handle(PushGateway $gateway, LiveActivities $activities): void
    {
        $order = Order::with(['delivery', 'branch.restaurant'])->find($this->orderId);
        $tokens = LiveActivityToken::where('order_id', $this->orderId)->orderBy('id')->get();

        if ($order === null || $tokens->isEmpty()) {
            return;
        }

        $now = now()->utc();
        $ended = $order->status->isTerminal();

        foreach ($tokens->groupBy(fn (LiveActivityToken $t): string => (string) $t->getAttribute('locale')) as $locale => $group) {
            $state = $activities->contentState($order, (string) $locale);

            $data = [
                'type' => LiveActivities::TYPE,
                'event' => $ended ? 'end' : 'update',
                'order_id' => (string) $order->public_id,
                // Seconds; Apple ignores an update older than one it has.
                'timestamp' => (string) $now->getTimestamp(),
                'content_state' => (string) json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            ];

            if ($ended) {
                $data['dismissal_date'] = (string) $now->copy()->addMinutes(self::DISMISS_AFTER_MINUTES)->getTimestamp();
            }

            $gateway->publish("order:{$order->public_id}", [
                'schema' => 1,
                'id' => (string) Str::uuid(),
                'app' => 'customer',
                'created_at' => $now->toIso8601ZuluString(),
                // A card update an hour late is worse than none.
                'expires_at' => $now->copy()->addHour()->toIso8601ZuluString(),
                'data' => $data,
                'deliveries' => $group->map(fn (LiveActivityToken $t): array => [
                    'device_id' => (int) $t->getKey(),
                    'service' => 'apns',
                    'platform' => 'ios',
                    'token' => (string) $t->getAttribute('token'),
                    // The card shows the content state; no alert text.
                    'title' => '',
                    'body' => '',
                ])->values()->all(),
            ]);
        }

        if ($ended) {
            LiveActivityToken::where('order_id', $this->orderId)->delete();
        }
    }

    /**
     * Every try failed: nothing was handed over, so no phone gets it. Said
     * loudly (log, Push health page, alert) instead of only landing among
     * the failed jobs.
     */
    public function failed(Throwable $e): void
    {
        app(PushMonitor::class)->handoverFailed('live activity', $e, null);
    }
}

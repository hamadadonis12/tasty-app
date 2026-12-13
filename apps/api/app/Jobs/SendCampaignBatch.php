<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Devices\PushMonitor;
use App\Application\Notifications\CampaignDelivery;
use App\Models\MarketingRun;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One batch of a campaign's sending, then the next (close-out: marketing
 * and push). Works like SendBroadcastBatch: batches one after another with a
 * pause (config marketing.pause_seconds), never two of one run at once,
 * resumable from the last person reached, and a batch of an older chain
 * (before a resume) stops when it sees the newer generation.
 */
final class SendCampaignBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 120;

    public int $maxExceptions = 5;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60, 120];

    public int $generation = 0;

    public function __construct(public readonly int $runId, int $generation = 0)
    {
        $this->generation = $generation;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(CampaignDelivery $delivery): void
    {
        $run = MarketingRun::query()->find($this->runId);
        if ($run === null) {
            return;
        }

        $lock = Cache::lock('marketing-run:'.$this->runId, $this->timeout);
        if (! $lock->get()) {
            $this->release(10);

            return;
        }

        try {
            $run->refresh();
            if ((int) $run->getAttribute('generation') !== $this->generation) {
                return;
            }

            $more = $delivery->sendRunBatch($run);
        } finally {
            $lock->release();
        }

        if ($more) {
            self::dispatch($this->runId, $this->generation)->delay(now()->addSeconds(max(0, (int) config('marketing.pause_seconds', 2))));
        }
    }

    public function failed(?Throwable $e): void
    {
        // Shown on the admin Push health page and alerted, not only here.
        if ($e !== null) {
            app(PushMonitor::class)->handoverFailed('campaign batch', $e);
        }

        MarketingRun::query()->whereKey($this->runId)
            ->where('generation', $this->generation)
            ->whereIn('status', ['queued', 'sending'])
            ->update(['status' => 'failed', 'finished_at' => now(), 'updated_at' => now()]);
    }
}

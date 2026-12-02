<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Providers\PushSender;
use App\Models\DeviceToken;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * One notification to every app install a person has registered.
 *
 * The title and body are translation keys, rendered per install in the
 * language that install registered with. Dead tokens are deleted as they are
 * found. A failure on one install does not stop the others; the job retries
 * only when every send failed.
 */
final class SendPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    /**
     * @param  array<string, string|int>  $replace
     * @param  array<string, string>  $data
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $app,
        public readonly string $title,
        public readonly string $body,
        public readonly array $replace = [],
        public readonly array $data = [],
    ) {}

    public function handle(PushSender $push): void
    {
        $devices = DeviceToken::where('user_id', $this->userId)->where('app', $this->app)->get();
        $failures = 0;

        foreach ($devices as $device) {
            try {
                $result = $push->send(
                    $device->token,
                    __($this->title, $this->replace, $device->locale),
                    __($this->body, $this->replace, $device->locale),
                    $this->data,
                );

                if ($result['unregistered']) {
                    $device->delete();
                }
            } catch (\Throwable $e) {
                $failures++;
                Log::warning('Push notification failed for one device.', [
                    'provider' => $push->name(),
                    'device' => $device->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($devices->isNotEmpty() && $failures === $devices->count()) {
            $this->release($this->backoff[$this->attempts() - 1] ?? 60);
        }
    }
}

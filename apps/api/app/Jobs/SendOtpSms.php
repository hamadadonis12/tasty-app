<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Providers\SmsSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Sending a one-time code through a real provider.
 *
 * Queued so a slow or failing provider costs a retry in a worker rather than
 * a customer staring at a spinner, and so a transient error is retried at all.
 * Only used when a real provider is configured: the simulated sender used
 * locally runs inline so the demo can show the code, and an unconfigured
 * production deployment refuses before any code is saved.
 *
 * The message body contains the code. The job is encrypted, so the code is
 * not sitting in Redis in plain text while it waits for a worker, and it is
 * never logged - a failure is recorded by provider and number only.
 */
final class SendOtpSms implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [5, 30];

    public function __construct(
        public readonly string $phone,
        #[\SensitiveParameter] public readonly string $message,
    ) {}

    public function handle(SmsSender $sms): void
    {
        $sms->send($this->phone, $this->message);
    }

    public function failed(\Throwable $e): void
    {
        Log::warning('A one-time code could not be delivered after retries.', [
            'provider' => app(SmsSender::class)->name(),
            'phone_suffix' => substr($this->phone, -3),
            'error' => $e->getMessage(),
        ]);
    }
}

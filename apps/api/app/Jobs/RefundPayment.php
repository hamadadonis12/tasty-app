<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Payments\PaymentService;
use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Give a cancelled order's money back through the provider (tracker RM-21).
 *
 * Queued after the cancellation commits, so a cancellation that rolls back
 * refunds nothing, and the provider is never called while order rows are
 * locked. Running it twice is safe: PaymentService::refund claims the refund
 * once and asks the provider with the same idempotency key every time.
 */
final class RefundPayment implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** A provider that is briefly down is asked again over about an hour. */
    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [60, 300, 900, 1800];

    public function __construct(public readonly int $paymentId)
    {
        $this->afterCommit();
    }

    public function handle(PaymentService $payments): void
    {
        $payment = Payment::query()->find($this->paymentId);

        if ($payment !== null) {
            $payments->refund($payment);
        }
    }

    /** Every try failed: the refund is now for operations to settle by hand. */
    public function failed(?Throwable $exception): void
    {
        app(PaymentService::class)->refundGaveUp($this->paymentId);
    }
}

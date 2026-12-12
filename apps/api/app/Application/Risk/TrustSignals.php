<?php

declare(strict_types=1);

namespace App\Application\Risk;

use App\Events\DriverLocationMocked;
use App\Events\PaymentFailed;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What other modules tell Risk, for the trust and safety rules (enterprise
 * gaps B4). Listed in ModuleListeners.
 *
 * Both run inside the sender's transaction. A failure here is reported and
 * swallowed: a payment's status or a driver's position must never be lost
 * because a counter could not be written.
 */
final class TrustSignals
{
    public function __construct(
        private readonly RiskEvents $events,
        private readonly RiskRules $rules,
    ) {}

    /** Counted against the phone, address and number the order came from. */
    public function paymentFailed(PaymentFailed $event): void
    {
        try {
            // A savepoint: a failure here must not spoil the sender's transaction.
            DB::transaction(fn () => $this->events->recordForOrder('payment_failed', $event->orderId));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Counted per driver; enough in the window raise a flag. */
    public function driverLocationMocked(DriverLocationMocked $event): void
    {
        try {
            DB::transaction(fn () => $this->countMocked($event));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function countMocked(DriverLocationMocked $event): void
    {
        $this->events->record('mock_location', RiskContext::fromRequest(), null, $event->userId);

        $rule = (array) ($this->rules->thresholds()['mock_location'] ?? []);

        if (! ($rule['enabled'] ?? false)) {
            return;
        }

        $window = max(1, (int) ($rule['window_minutes'] ?? 60));
        $count = $this->events->count('mock_location', 'user', [$event->userId], $window);

        if ($count >= max(1, (int) ($rule['count'] ?? 3))) {
            $this->rules->flagDriver('mock_location', $event->driverId, [
                'positions' => $count,
                'window_minutes' => $window,
                'source' => $event->source,
            ]);
        }
    }
}

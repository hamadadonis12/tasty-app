<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Payments\PaymentService;
use App\Infrastructure\Payments\SimulatedPaymentGateway;
use App\Models\Payment;
use Illuminate\Console\Command;

/**
 * Answer a simulated payment, as the provider would.
 *
 * Sends a signed callback through the same path a real provider's takes.
 * Refuses outside local and testing, and for any payment the simulated
 * gateway did not start.
 */
final class SimulatePayment extends Command
{
    protected $signature = 'payments:simulate {payment : The payment id} {outcome=succeeded : succeeded or failed} {--reason= : Why it failed}';

    protected $description = 'Send a signed provider callback for a simulated payment (local only)';

    public function handle(PaymentService $payments): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Simulated payments exist only in local and testing.');

            return self::FAILURE;
        }

        $payment = Payment::where('public_id', $this->argument('payment'))->where('provider', 'simulated')->first();

        if ($payment === null || $payment->provider_reference === null) {
            $this->error('No simulated payment with that id is waiting for an answer.');

            return self::FAILURE;
        }

        $callback = SimulatedPaymentGateway::fromConfig()->callbackFor($payment, (string) $this->argument('outcome'), $this->option('reason'));
        $result = $payments->applyCallback('simulated', $callback['body'], $callback['headers']);

        $this->info("Payment {$payment->public_id} is now {$result?->status->value}.");

        return self::SUCCESS;
    }
}

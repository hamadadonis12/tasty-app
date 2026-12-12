<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Orders\AutoAcceptOrders;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * One try at accepting a new order for a branch that accepts automatically
 * (restaurant ops, item 3). Safe to run twice: the second finds the order
 * accepted already and does nothing. The scheduled sweep covers a job that
 * never runs.
 */
final class AcceptOrderAutomatically implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $orderId) {}

    public function handle(AutoAcceptOrders $autoAccept): void
    {
        $autoAccept->attempt($this->orderId);
    }
}

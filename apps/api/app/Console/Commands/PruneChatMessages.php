<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Deliveries\DeliveryChat;
use Illuminate\Console\Command;

/**
 * Delete chat messages between customers and drivers older than the
 * retention period, 30 days by default (docs/ops/order-chat.md).
 */
final class PruneChatMessages extends Command
{
    protected $signature = 'chat:prune';

    protected $description = 'Delete customer-driver chat messages older than the retention period (30 days)';

    public function handle(DeliveryChat $chat): int
    {
        $this->info($chat->prune().' message(s) deleted.');

        return self::SUCCESS;
    }
}

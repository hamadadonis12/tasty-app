<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Deliveries\DeliveryChat;
use App\Models\OrderChatMessage;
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
        $deleted = $chat->prune();

        // The restaurant's messages with drivers and customers: the same 30 days.
        $days = max(1, (int) config('chat.retention_days', 30));
        do {
            $ids = OrderChatMessage::query()->where('created_at', '<', now()->subDays($days))->limit(1000)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : OrderChatMessage::query()->whereIn('id', $ids)->delete();
        } while ($ids->count() === 1000);

        $this->info($deleted.' message(s) deleted.');

        return self::SUCCESS;
    }
}

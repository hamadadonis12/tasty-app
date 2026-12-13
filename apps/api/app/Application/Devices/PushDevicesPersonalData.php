<?php

declare(strict_types=1);

namespace App\Application\Devices;

use App\Application\Privacy\PersonalDataSection;
use App\Models\DeviceToken;

/**
 * The phones that can receive this person's push notifications, for
 * "Download my data" (staging QA Q2). The push token itself is not shown:
 * it is a key to send to that phone, not information about the person.
 */
final class PushDevicesPersonalData implements PersonalDataSection
{
    public function key(): string
    {
        return 'push_devices';
    }

    /** @return list<array{platform: string, app: string, language: string, added_at: string|null, last_seen_at: string|null, removed_at: string|null}> */
    public function export(int $userId, ?int $customerId): array
    {
        return DeviceToken::query()->where('user_id', $userId)->orderBy('id')->get()
            ->map(fn (DeviceToken $d): array => [
                'platform' => (string) $d->getAttribute('platform'),
                'app' => (string) $d->getAttribute('app'),
                'language' => (string) $d->getAttribute('locale'),
                'added_at' => $d->getAttribute('created_at')?->toIso8601String(),
                'last_seen_at' => $d->getAttribute('last_seen_at')?->toIso8601String(),
                // Kept for a while after the phone stopped taking pushes.
                'removed_at' => $d->getAttribute('unregistered_at')?->toIso8601String(),
            ])->values()->all();
    }
}

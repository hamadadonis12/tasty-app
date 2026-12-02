<?php

declare(strict_types=1);

namespace App\Application\Devices;

use App\Models\DeviceToken;
use Illuminate\Support\Facades\Log;

/**
 * Acts on what happened to a push on one phone.
 *
 * A dead token (app removed, token replaced) is forgotten, so it is not sent
 * to again. The phone itself stays on record: it still signed in, and it may
 * register a new token later. Only a row the token itself identified (from
 * older app versions, without an install id) is removed.
 *
 * Safe to run twice for the same result, as Kafka may deliver it again: the
 * token must still match, so a phone that has since registered a new token
 * keeps it.
 */
final class PushResultHandler
{
    /**
     * @param  array<string, mixed>  $result  one message from push.results
     */
    public function handle(array $result): void
    {
        $deviceId = $result['device_id'] ?? null;
        $token = $result['token'] ?? null;
        $status = $result['status'] ?? null;

        if (! is_int($deviceId) || ! is_string($token) || $token === '' || ! is_string($status)) {
            Log::warning('Push result ignored: not in the expected shape.');

            return;
        }

        if ($status === 'unregistered') {
            $device = DeviceToken::whereKey($deviceId)->where('token', $token)->first();

            if ($device === null) {
                return;
            }

            $device->getAttribute('install_id') === null
                ? $device->delete()
                : $device->forceFill(['token' => null, 'push_service' => null])->save();

            return;
        }

        if ($status === 'failed') {
            Log::warning('Push notification could not be delivered.', [
                'device' => $deviceId,
                'service' => $result['service'] ?? null,
                'error' => $result['error'] ?? null,
                'notification' => $result['notification_id'] ?? null,
            ]);
        }
    }
}

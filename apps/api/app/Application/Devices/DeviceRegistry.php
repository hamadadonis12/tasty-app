<?php

declare(strict_types=1);

namespace App\Application\Devices;

use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Every phone a person uses, from sign-up on.
 *
 * Each sign-up and sign-in records the phone's system (iOS, Android, or
 * Huawei without Google services), its model and versions, and its push
 * token when it has one. One row per install: the app's own random install
 * id identifies the phone, because a push token can be missing (no Firebase
 * yet) and changes on its own.
 */
final class DeviceRegistry
{
    /** At most this many phones per account and app; the oldest seen go. */
    public const MAX_DEVICES = 10;

    /**
     * Validation for a device block, under a prefix such as "device.".
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $prefix = 'device.', bool $required = false): array
    {
        $parent = rtrim($prefix, '.');
        $needed = $parent === '' ? 'required' : 'required_with:'.$parent;

        return ($parent === '' ? [] : [$parent => [$required ? 'required' : 'sometimes', 'array']]) + [
            $prefix.'install_id' => [$needed, 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            $prefix.'platform' => [$needed, Rule::in(['ios', 'android', 'huawei', 'web'])],
            $prefix.'push_token' => ['nullable', 'string', 'max:512'],
            $prefix.'push_service' => ['nullable', Rule::in(['fcm', 'hms'])],
            // An iPhone's call push token (PushKit), for in-app calls with the
            // app closed (docs/ops/in-app-calls.md). Empty forgets it.
            $prefix.'voip_token' => ['nullable', 'string', 'max:512', 'regex:/^[A-Fa-f0-9]*$/'],
            $prefix.'model' => ['nullable', 'string', 'max:80'],
            $prefix.'os_version' => ['nullable', 'string', 'max:40'],
            $prefix.'app_version' => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * Record this phone against the account.
     *
     * @param  array<string, mixed>  $device  validated by {@see rules()}
     */
    public function record(User $user, string $app, array $device, string $locale, bool $atSignup = false): DeviceToken
    {
        return DB::transaction(function () use ($user, $app, $device, $locale, $atSignup): DeviceToken {
            $token = isset($device['push_token']) && $device['push_token'] !== '' ? (string) $device['push_token'] : null;

            // A token another account held moves here: the phone changed
            // hands, and the previous owner must stop receiving this one's
            // notifications.
            if ($token !== null) {
                // Older rows without an install id have nothing else to keep.
                DeviceToken::where('token', $token)->whereNull('install_id')->delete();
                DeviceToken::where('token', $token)->whereNotNull('install_id')
                    ->where(fn ($q) => $q->where('app', '!=', $app)->orWhere('install_id', '!=', (string) $device['install_id']))
                    ->update(['token' => null]);
            }

            // The same for the call push token: one phone rings for one account.
            $voip = isset($device['voip_token']) && $device['voip_token'] !== '' ? (string) $device['voip_token'] : null;
            if ($voip !== null) {
                DeviceToken::where('voip_token', $voip)
                    ->where(fn ($q) => $q->where('app', '!=', $app)->orWhere('install_id', '!=', (string) $device['install_id'])->orWhereNull('install_id'))
                    ->update(['voip_token' => null]);
            }

            $record = DeviceToken::firstOrNew(['app' => $app, 'install_id' => (string) $device['install_id']]);

            // The same install signing in to another account starts afresh:
            // nothing of the previous owner's carries over.
            $sameOwner = $record->exists && (int) $record->getAttribute('user_id') === (int) $user->id;
            $previous = fn (string $field): mixed => $sameOwner ? $record->getAttribute($field) : null;

            $record->forceFill([
                'user_id' => $user->id,
                'platform' => (string) $device['platform'],
                'token' => $token ?? $previous('token'),
                'push_service' => $token !== null
                    ? ($device['push_service'] ?? ($device['platform'] === 'huawei' ? 'hms' : 'fcm'))
                    : $previous('push_service'),
                // Sent only by apps that make calls; absent keeps the one held.
                'voip_token' => array_key_exists('voip_token', $device)
                    ? (((string) $device['voip_token']) !== '' && $device['platform'] === 'ios' ? (string) $device['voip_token'] : null)
                    : $previous('voip_token'),
                'model' => $device['model'] ?? $previous('model'),
                'os_version' => $device['os_version'] ?? $previous('os_version'),
                'app_version' => $device['app_version'] ?? $previous('app_version'),
                'locale' => $locale,
                'last_seen_at' => now(),
                'registered_at_signup' => (bool) $previous('registered_at_signup') || $atSignup,
            ])->save();

            $keep = DeviceToken::where('user_id', $user->id)->where('app', $app)
                ->orderByDesc('last_seen_at')->orderByDesc('id')
                ->limit(self::MAX_DEVICES)->pluck('id');
            DeviceToken::where('user_id', $user->id)->where('app', $app)->whereNotIn('id', $keep)->delete();

            // Every account this install has been used by, for the shared
            // device risk rule (audit G-118).
            DB::table('device_accounts')->upsert([[
                'app' => $app,
                'install_id' => (string) $device['install_id'],
                'user_id' => $user->id,
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]], ['app', 'install_id', 'user_id'], ['last_seen_at']);

            return $record;
        });
    }

    /**
     * Records the phone a sign-up or sign-in came from, when the app sent
     * one. Never fails the sign-in: a phone that could not be recorded is
     * reported and registers again through POST /devices.
     */
    public function recordFromRequest(Request $request, User $user, string $app, bool $atSignup = false): void
    {
        $device = $request->input('device');

        if (! is_array($device) || ! isset($device['install_id'], $device['platform'])) {
            return;
        }

        try {
            $this->record($user, $app, $device, app()->getLocale(), $atSignup);
        } catch (Throwable $e) {
            report($e);
        }
    }
}

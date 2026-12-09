<?php

declare(strict_types=1);

namespace App\Application\Partners;

use App\Models\PartnerApiKey;
use App\Models\PartnerApp;

/**
 * Who is calling the partner API (tracker G-126).
 *
 * A key reads tlp_<prefix>_<secret>. The prefix finds the row; the whole key
 * is compared as a SHA-256 hash in constant time. A revoked or expired key,
 * or a key of a switched-off app, is the same as no key.
 */
final class PartnerKeys
{
    public function authenticate(string $token): ?PartnerApiKey
    {
        if (preg_match('/^tlp_([a-z0-9]{8,16})_[A-Za-z0-9]{20,}$/', $token, $m) !== 1) {
            return null;
        }

        $key = PartnerApiKey::query()->where('prefix', $m[1])->first();

        if ($key === null || ! hash_equals($key->key_hash, hash('sha256', $token)) || ! $key->isUsable()) {
            return null;
        }

        $app = PartnerApp::query()->find($key->partner_app_id);

        if (! $app instanceof PartnerApp || ! $app->active) {
            return null;
        }

        $key->setRelation('app', $app);

        // At most once a minute, so a busy partner does not write on every call.
        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
            PartnerApiKey::query()->whereKey($key->id)->update(['last_used_at' => now()]);
        }

        return $key;
    }

    public static function allows(PartnerApp $app, string $scope): bool
    {
        return in_array($scope, (array) $app->scopes, true);
    }
}

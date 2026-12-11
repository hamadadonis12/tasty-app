<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An app install that can receive push notifications.
 *
 * The token itself is a credential for sending to that phone, so it is never
 * returned by the API once registered.
 */
final class DeviceToken extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'token', 'platform', 'app', 'locale', 'last_seen_at',
        'install_id', 'push_service', 'model', 'os_version', 'app_version', 'registered_at_signup',
    ];

    protected $hidden = ['token', 'voip_token'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'registered_at_signup' => 'boolean', 'unregistered_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

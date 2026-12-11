<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The push token of one iPhone Live Activity: one order, on one phone.
 *
 * A credential for updating that card, so it is never returned by the API.
 * Deleted when the order ends, when the app ends the card, or when Apple
 * says it is no longer valid.
 */
final class LiveActivityToken extends Model
{
    use HasFactory;

    protected $fillable = ['order_id', 'user_id', 'install_id', 'token', 'locale'];

    protected $hidden = ['token'];
}

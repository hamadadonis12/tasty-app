<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\EncryptedText;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Concerns\HasEncryptedPhone;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * Typed here because the static analyser cannot follow the migrations that
 * reworked this column (case-insensitive uniqueness, customer emails moved
 * off logins); the database has it as a required varchar (tracker G-60).
 *
 * @property string $email
 */
#[Fillable(['name', 'email', 'phone', 'password'])]
#[Hidden(['password', 'remember_token', 'phone_hash', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasEncryptedPhone, HasFactory, HasRoles, Notifiable;

    /**
     * Roles and permissions are registered against the web guard only.
     *
     * Without this, a driver authenticated by a Sanctum token resolves to the
     * `sanctum` guard and every permission check throws "permission does not
     * exist for guard sanctum" - which would surface as a 500 rather than a
     * clean 403, turning an authorization decision into an outage.
     */
    protected string $guard_name = 'web';

    protected static function booted(): void
    {
        static::creating(function (self $user): void {
            $user->public_id ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            // Encrypted, looked up through phone_hash (tracker G-71).
            'phone' => EncryptedText::class,
            'password' => 'hashed',
            'suspended_at' => 'datetime',
            'account_deleted_at' => 'datetime',
            'last_login_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /**
     * Deleted by its owner (AccountDeletion): anonymised and suspended for
     * good. Not the same as suspended - support may not reinstate it, change
     * it or give it anything (PR #60 review, NF-166).
     */
    public function isDeleted(): bool
    {
        return $this->account_deleted_at !== null;
    }

    public function primaryRole(): ?Role
    {
        // An administrator also holds their permission roles ("admin:..."),
        // which are not account types (tracker B1).
        foreach ($this->getRoleNames() as $name) {
            $role = Role::tryFrom((string) $name);
            if ($role !== null) {
                return $role;
            }
        }

        return null;
    }

    public function isDriver(): bool
    {
        return $this->hasRole(Role::Driver->value);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(Role::TastyLifeAdmin->value);
    }

    /**
     * Suspend the account and cut every live session.
     *
     * Revoking the tokens here rather than relying on the next login attempt is
     * the point: a suspended driver holding a valid bearer token must lose
     * access immediately, not at the end of their shift.
     */
    public function suspend(string $reason, ?self $by = null): void
    {
        $this->forceFill([
            'suspended_at' => now(),
            'suspended_reason' => $reason,
            'suspended_by' => $by?->id,
        ])->save();

        $this->tokens()->delete();
    }

    public function reinstate(): void
    {
        // A deleted account stays stopped, whoever asks.
        if ($this->isDeleted()) {
            throw DomainException::of(ErrorCode::AccountDeleted);
        }

        $this->forceFill([
            'suspended_at' => null,
            'suspended_reason' => null,
            'suspended_by' => null,
        ])->save();
    }

    /**
     * Stored lowercase, so one address is one account however it is typed.
     * The database enforces uniqueness on lower(email) as well.
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => $value === null ? null : mb_strtolower(trim($value)),
        );
    }
}

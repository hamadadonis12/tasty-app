<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Accounts\AdminRole;
use App\Domain\Accounts\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    protected static ?string $password = null;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+2439'.fake()->unique()->numerify('########'),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    public function suspended(string $reason = 'Suspended for testing'): static
    {
        return $this->state(fn (): array => [
            'suspended_at' => now(),
            'suspended_reason' => $reason,
        ]);
    }

    public function withRole(Role $role): static
    {
        return $this->afterCreating(fn (User $user) => $user->assignRole($role->value));
    }

    /**
     * An administrator who may do everything: the account type plus the
     * Super admin role (tracker B1). Use adminWith() for a limited one.
     */
    public function admin(): static
    {
        return $this->adminWith(AdminRole::SuperAdmin);
    }

    /** An administrator holding only these ready-made roles. */
    public function adminWith(AdminRole ...$roles): static
    {
        return $this->afterCreating(function (User $user) use ($roles): void {
            $user->assignRole(Role::TastyLifeAdmin->value);
            foreach ($roles as $role) {
                $user->assignRole($role->roleName());
            }
        });
    }

    public function owner(): static
    {
        return $this->withRole(Role::RestaurantOwner);
    }

    public function staff(): static
    {
        return $this->withRole(Role::RestaurantStaff);
    }

    public function driver(): static
    {
        return $this->withRole(Role::Driver);
    }
}

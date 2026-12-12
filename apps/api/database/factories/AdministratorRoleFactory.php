<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AdministratorRole;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Test data for AdministratorRole (tracker B1): a team's own role with no
 * permissions yet, and the permission-table role behind it.
 *
 * @extends Factory<AdministratorRole>
 */
class AdministratorRoleFactory extends Factory
{
    protected $model = AdministratorRole::class;

    public function definition(): array
    {
        $key = 'custom_'.Str::lower(Str::random(12));

        return [
            'public_id' => (string) Str::uuid(),
            'role_id' => fn (): int => (int) Role::create(['name' => 'admin:'.$key, 'guard_name' => 'web'])->getKey(),
            'key' => $key,
            'name' => fake()->unique()->words(2, true),
            'is_system' => false,
        ];
    }
}

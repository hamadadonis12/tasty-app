<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DriverAgreement;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for a version of the driver agreement (tracker G-121): a draft
 * unless published().
 *
 * @extends Factory<DriverAgreement>
 */
class DriverAgreementFactory extends Factory
{
    protected $model = DriverAgreement::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'version' => 'v'.fake()->unique()->numerify('####'),
            'title' => 'Conditions des livreurs',
            'body' => 'Le livreur accepte de livrer les commandes avec soin et dans les délais.',
            'language' => 'fr',
        ];
    }

    /** In force from now (or the given moment). */
    public function published(?\DateTimeInterface $at = null): static
    {
        return $this->state(fn (): array => ['published_at' => $at ?? now()]);
    }
}

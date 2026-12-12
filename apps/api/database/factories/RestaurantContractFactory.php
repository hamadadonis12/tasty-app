<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\RestaurantContract;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for a restaurant contract version (close-out A5): a general
 * draft at 15%; published() puts it in force.
 *
 * @extends Factory<RestaurantContract>
 */
class RestaurantContractFactory extends Factory
{
    protected $model = RestaurantContract::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'version' => 'v-'.Str::lower(Str::random(8)),
            'title' => 'Contrat de partenariat TastyLife',
            'body' => 'Le restaurant confie à TastyLife la vente de ses plats en ligne.',
            'commission_bps' => 1500,
            'payout_terms' => 'Paiement chaque lundi, sur le compte vérifié.',
            'language' => 'fr',
        ];
    }

    public function published(): static
    {
        return $this->state(fn (): array => ['published_at' => now()]);
    }
}

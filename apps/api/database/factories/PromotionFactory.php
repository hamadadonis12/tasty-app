<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Promotions\PromotionPlacement;
use App\Domain\Promotions\PromotionState;
use App\Models\Promotion;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Promotion> */
class PromotionFactory extends Factory
{
    protected $model = Promotion::class;

    public function definition(): array
    {
        return [
            'restaurant_id' => Restaurant::factory(),
            'branch_id' => null,
            'type' => 'manual',
            'placement' => PromotionPlacement::ExploreFeatured,
            'priority' => 10,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addDays(7),
            'state' => PromotionState::Active,
        ];
    }

    public function state_(PromotionState $state): static
    {
        return $this->state(fn (): array => ['state' => $state]);
    }

    public function priority(int $priority): static
    {
        return $this->state(fn (): array => ['priority' => $priority]);
    }

    public function scheduledFor(\DateTimeInterface $start): static
    {
        return $this->state(fn (): array => [
            'starts_at' => $start,
            'state' => PromotionState::Scheduled,
        ]);
    }

    public function endedAt(\DateTimeInterface $end): static
    {
        return $this->state(fn (): array => ['ends_at' => $end]);
    }
}

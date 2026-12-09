<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Domain\Restaurants\RestaurantStatus;
use App\Models\Restaurant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * The administrators' restaurant list filters, shared by the restaurants
 * page and the restaurants download (tracker G-129).
 */
final class AdminRestaurantSearch
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(array_map(fn ($s) => $s->value, RestaurantStatus::cases()))],
            'search' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * Unordered; the caller orders and pages.
     *
     * @param  array<string, mixed>  $filters  validated against rules()
     * @return Builder<Restaurant>
     */
    public function query(array $filters, ?string $connection = null): Builder
    {
        $term = trim((string) ($filters['search'] ?? ''));
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        return Restaurant::on($connection)
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when($term !== '', fn ($q) => $q->where('name', 'ilike', $like));
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Models\Branch;
use App\Models\Restaurant;
use Illuminate\Support\Collection;

final class RestaurantResource
{
    /** @param  Collection<int, Branch>|null  $branches */
    public static function make(Restaurant $restaurant, ?Collection $branches = null): array
    {
        $branches ??= $restaurant->branches;

        return [
            'id' => $restaurant->public_id,
            'name' => $restaurant->name,
            'slug' => $restaurant->slug,
            'description' => $restaurant->description,
            'status' => $restaurant->status->value,
            'is_orderable' => $restaurant->isOrderable(),
            'branches' => $branches->map(fn ($b) => BranchResource::make($b))->values()->all(),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Concerns;

use App\Application\Cities\AdminCityScope;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The admin endpoints' one way to keep an administrator to their cities
 * (tracker B1). See AdminCityScope: a list leaves other cities out, and a
 * page about something elsewhere is "not found".
 */
trait LimitsToAdminCities
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  string  $path  the city column, through relations: "city_id", "branch.city_id", "order.branch.city_id"
     * @return Builder<TModel>
     */
    protected function inAdminCities(Builder $query, string $path): Builder
    {
        return app(AdminCityScope::class)->restrict($query, request()->user(), $path);
    }

    /** @return list<int>|null the cities the signed-in administrator is limited to; null for every city */
    protected function adminCityIds(): ?array
    {
        return app(AdminCityScope::class)->cityIds(request()->user());
    }

    /**
     * For figures that cannot yet be split by city (the finance overview,
     * business analytics, list downloads): an administrator limited to
     * cities is refused rather than shown every city's numbers.
     */
    protected function refuseWhenLimitedToCities(): void
    {
        if ($this->adminCityIds() !== null) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('This covers every city. You work in some cities only, so it is not available to you.'));
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Cities\CityDirectory;
use App\Application\Reporting\BusinessAnalytics;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Business figures for a period and a city (tracker G-82, G-74).
 *
 * Read from the replica when there is one (audit G-81). The period defaults
 * to the last thirty days, today included, on the city's clock.
 */
final class AnalyticsController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(
        private readonly BusinessAnalytics $analytics,
        private readonly CityDirectory $cities,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminReportView);
        // Platform-wide figures (tracker B1).
        $this->refuseWhenLimitedToCities();

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'city_id' => ['nullable', 'uuid'],
        ]);

        $city = isset($validated['city_id'])
            ? City::where('public_id', $validated['city_id'])->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound))
            : null;
        $tz = $this->cities->timezone($city?->getKey());

        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'], $tz) : CarbonImmutable::now($tz);
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'], $tz) : $to->subDays(29);

        if ($from->startOfDay()->diffInDays($to->startOfDay()) + 1 > BusinessAnalytics::MAX_DAYS) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'to' => [__('Choose a period of at most :days days.', ['days' => BusinessAnalytics::MAX_DAYS])],
            ]);
        }

        return ApiResponse::data($this->analytics->for($from, $to, $city, $tz));
    }
}

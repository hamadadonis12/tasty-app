<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Cities\CityDirectory;
use App\Domain\Deliveries\DeliveryStage;
use App\Models\Delivery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The administrators' delivery list filters, shared by the deliveries page
 * and the deliveries download (tracker G-129), so both hold the same rows.
 */
final class AdminDeliverySearch
{
    public function __construct(private readonly CityDirectory $cities) {}

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'stage' => ['nullable', Rule::in(array_map(fn ($s) => $s->value, DeliveryStage::cases()))],
            'stuck' => ['nullable', 'boolean'],
            'needs_help' => ['nullable', 'boolean'],
            // Only deliveries carried together with another (G-124).
            'grouped' => ['nullable', 'boolean'],
            // Created on these days, on the default city's clock (G-117).
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * Unordered; the caller orders and pages.
     *
     * @param  array<string, mixed>  $filters  validated against rules()
     * @return Builder<Delivery>
     */
    public function query(array $filters, ?string $connection = null): Builder
    {
        $tz = $this->cities->timezone(null);

        return Delivery::on($connection)
            ->when(isset($filters['stage']), fn ($q) => $q->where('stage', $filters['stage']))
            /*
             * "Stuck" is a live delivery that has not moved for fifteen
             * minutes. It is the queue an operator actually works from - a
             * plain list of everything in flight buries the three that need a
             * person among the forty that are fine.
             */
            ->when(filter_var($filters['stuck'] ?? false, FILTER_VALIDATE_BOOLEAN), fn ($q) => $q->stuck())
            // Drivers who asked for help and are still waiting (NF-102), and
            // deliveries the system handed to operations (report R1, bug 6).
            ->when(filter_var($filters['needs_help'] ?? false, FILTER_VALIDATE_BOOLEAN), fn ($q) => $q
                ->where(fn ($w) => $w->whereNotNull('help_requested_at')->orWhereNotNull('escalated_at'))
                ->whereNotIn('stage', ['delivered', 'cancelled', 'reassigned']))
            ->when(filter_var($filters['grouped'] ?? false, FILTER_VALIDATE_BOOLEAN), fn ($q) => $q->whereNotNull('group_id'))
            ->when(isset($filters['from']), fn ($q) => $q->where('created_at', '>=', Carbon::parse((string) $filters['from'], $tz)->startOfDay()->utc()))
            ->when(isset($filters['to']), fn ($q) => $q->where('created_at', '<', Carbon::parse((string) $filters['to'], $tz)->addDay()->startOfDay()->utc()));
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\CashLimits;
use App\Application\Customers\CatalogueCache;
use App\Application\Money\ExchangeRates;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Resources\CataloguePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\DeliveryZone;
use App\Models\District;
use App\Models\Driver;
use App\Models\ExchangeRate;
use App\Models\Restaurant;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Cities, their districts and coverage zones, and exchange rates
 * (audit G-117, G-111, G-122).
 */
final class CityController extends Controller
{
    use RequiresPermission;

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);

        return ApiResponse::data(City::orderByDesc('is_default')->orderBy('name')->get()->map(fn (City $c): array => CataloguePresenter::city($c) + [
            'districts' => District::where('city_id', $c->getKey())->orderBy('position')->orderBy('name')->get()
                ->map(fn (District $d): array => ['id' => $d->getAttribute('public_id'), 'code' => $d->getAttribute('code'),
                    'name' => $d->getAttribute('name'), 'active' => (bool) $d->getAttribute('active')])->values()->all(),
            'zones' => DeliveryZone::where('city_id', $c->getKey())->orderBy('name')->get()
                ->map(fn (DeliveryZone $z): array => ['id' => $z->public_id, 'name' => $z->name, 'active' => (bool) $z->active])->values()->all(),
            'restaurants' => Restaurant::where('city_id', $c->getKey())->count(),
            'drivers' => Driver::where('city_id', $c->getKey())->count(),
            // Proof-of-delivery photo before the hand-over code (feature #41):
            // null follows the platform setting, which is reported beside it.
            'proof_photo_required' => $c->getAttribute('proof_photo_required') === null ? null : (bool) $c->getAttribute('proof_photo_required'),
            'proof_photo_required_by_platform' => (bool) config('handover.proof_photo.required', false),
            // Driver cash limit (enterprise gaps B2): what the city set (null
            // follows the platform), and what applies.
            'cash_limit_minor' => $c->getAttribute('cash_limit_minor') === null ? null : (int) $c->getAttribute('cash_limit_minor'),
            'cash_warning_minor' => $c->getAttribute('cash_warning_minor') === null ? null : (int) $c->getAttribute('cash_warning_minor'),
            'cash_hand_in_note' => $c->getAttribute('cash_hand_in_note'),
            'cash_limit_in_force' => CashLimits::of($c),
        ])->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate($this->rules(creating: true));

        $this->checkCashLimit(new City, $validated);
        $city = City::create($validated + ['active' => $validated['active'] ?? true, 'is_default' => false]);
        app(AuditLogger::class)->record('city.created', $city, $request->user(), null, null, $validated);

        return ApiResponse::data(CataloguePresenter::city($city), status: 201);
    }

    public function update(Request $request, string $city): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate($this->rules(creating: false));
        $model = $this->city($city);

        // Changing a city's currency would relabel every price in it.
        if (isset($validated['currency']) && $validated['currency'] !== $model->getAttribute('currency')
            && Restaurant::where('city_id', $model->getKey())->exists()) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'currency' => [__('A city with restaurants cannot change currency.')],
            ]);
        }

        if (($validated['active'] ?? true) === false && $model->getAttribute('is_default')) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['active' => [__('The default city cannot be switched off.')]]);
        }

        $this->checkCashLimit($model, $validated);

        $before = $model->only(array_keys($validated));
        $model->forceFill($validated)->save();
        app(AuditLogger::class)->record('city.updated', $model, $request->user(), null, $before, $validated);
        app(CatalogueCache::class)->bump();

        return ApiResponse::data(CataloguePresenter::city($model));
    }

    public function storeDistrict(Request $request, string $city): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'position' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);
        $model = $this->city($city);
        $code = Str::slug($validated['name']);

        if (District::where('city_id', $model->getKey())->where('code', $code)->exists()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['name' => [__('That district already exists in this city.')]]);
        }

        $district = District::create(['city_id' => $model->getKey(), 'code' => $code, 'name' => $validated['name'],
            'position' => $validated['position'] ?? 0]);

        return ApiResponse::data(['id' => $district->getAttribute('public_id'), 'code' => $code, 'name' => $validated['name'], 'active' => true], status: 201);
    }

    public function updateDistrict(Request $request, string $district): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'active' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ]);
        $model = District::where('public_id', $district)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $model->forceFill($validated)->save();
        app(CatalogueCache::class)->bump();

        return ApiResponse::data(['id' => $model->getAttribute('public_id'), 'code' => $model->getAttribute('code'),
            'name' => $model->getAttribute('name'), 'active' => (bool) $model->getAttribute('active')]);
    }

    /**
     * Move a restaurant, a driver or a coverage zone to another city.
     */
    public function assign(Request $request, string $kind, string $id): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate(['city_id' => ['required', 'uuid']]);
        $city = $this->city($validated['city_id']);

        $record = match ($kind) {
            'restaurants' => Restaurant::where('public_id', $id)->first(),
            'drivers' => Driver::where('public_id', $id)->first(),
            'delivery-zones' => DeliveryZone::where('public_id', $id)->first(),
            default => null,
        } ?? throw DomainException::of(ErrorCode::NotFound);

        if ($record instanceof Restaurant && $record->getAttribute('currency') !== $city->getAttribute('currency')) {
            throw DomainException::of(ErrorCode::CurrencyMismatch, [
                'city_id' => [__('This restaurant prices in a different currency from that city.')],
            ]);
        }

        DB::transaction(function () use ($record, $city, $request): void {
            $before = $record->getAttribute('city_id');
            $record->forceFill(['city_id' => $city->getKey()])->save();
            if ($record instanceof Restaurant) {
                // Its branches move with it and lose a district of the old city.
                $record->branches()->update(['city_id' => $city->getKey(), 'district_id' => null]);
            }
            app(AuditLogger::class)->record('city.assigned', $record, $request->user(), null, ['city_id' => $before], ['city_id' => $city->getKey()]);
        });
        app(CatalogueCache::class)->bump();

        return ApiResponse::data(['id' => $id, 'city_id' => $city->getAttribute('public_id')]);
    }

    // --- Exchange rates -------------------------------------------------------

    public function rates(Request $request, ExchangeRates $rates): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);

        $current = [];
        foreach (Currency::cases() as $from) {
            foreach (Currency::cases() as $to) {
                if ($from !== $to) {
                    $rate = $rates->rateFor($from, $to);
                    $current[] = ['base_currency' => $from->value, 'quote_currency' => $to->value, 'rate' => $rate === null ? null : (string) $rate->toScale(8, RoundingMode::HalfUp)];
                }
            }
        }

        return ApiResponse::data([
            'currencies' => Currency::codes(),
            'current' => $current,
            'history' => ExchangeRate::with('creator:id,name')->orderByDesc('effective_at')->orderByDesc('id')->limit(100)->get()
                ->map(fn (ExchangeRate $r): array => [
                    'id' => $r->getAttribute('public_id'),
                    'base_currency' => $r->getAttribute('base_currency'),
                    'quote_currency' => $r->getAttribute('quote_currency'),
                    'rate' => (string) $r->getAttribute('rate'),
                    'effective_at' => $r->getAttribute('effective_at')?->toIso8601String(),
                    'entered_by' => $r->getRelationValue('creator')?->getAttribute('name'),
                    'note' => $r->getAttribute('note'),
                ])->values()->all(),
        ]);
    }

    public function storeRate(Request $request, ExchangeRates $rates): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCityManage);
        $validated = $request->validate([
            'base_currency' => ['required', Rule::in(Currency::codes())],
            'quote_currency' => ['required', Rule::in(Currency::codes()), 'different:base_currency'],
            'rate' => ['required', 'numeric', 'gt:0', 'max:1000000000', 'regex:/^\d+(\.\d{1,8})?$/'],
            'effective_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $row = $rates->record(
            Currency::from($validated['base_currency']),
            Currency::from($validated['quote_currency']),
            (string) $validated['rate'],
            isset($validated['effective_at']) ? CarbonImmutable::parse($validated['effective_at']) : CarbonImmutable::now(),
            $request->user(),
            $validated['note'] ?? null,
        );

        return ApiResponse::data(['id' => $row->getAttribute('public_id'), 'rate' => (string) $row->getAttribute('rate')], status: 201);
    }

    /** @return array<string, array<int, mixed>> */
    private function rules(bool $creating): array
    {
        $r = $creating ? 'required' : 'sometimes';

        // The code is a stable handle: set once, never changed.
        return ($creating ? ['code' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/', Rule::unique('cities', 'code')]] : []) + [
            'name' => [$r, 'string', 'max:120'],
            'country_code' => [$r, 'string', 'size:2', 'regex:/^[A-Z]{2}$/'],
            'timezone' => [$r, 'string', 'timezone:all'],
            'currency' => [$r, Rule::in(Currency::codes())],
            'support_phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'support_email' => ['sometimes', 'nullable', 'email', 'max:160'],
            'support_whatsapp' => ['sometimes', 'nullable', 'string', 'max:32'],
            'active' => ['sometimes', 'boolean'],
            // Feature #41: true or false for this city, null to follow the platform.
            'proof_photo_required' => ['sometimes', 'nullable', 'boolean'],
            // Driver cash limit (enterprise gaps B2), in the city's currency,
            // minor units; null follows the platform setting.
            'cash_limit_minor' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000000'],
            'cash_warning_minor' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000000'],
            'cash_hand_in_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * The warning comes before the limit: never above it, with the values
     * after this change (one may be changed without the other).
     *
     * @param  array<string, mixed>  $validated
     */
    private function checkCashLimit(City $city, array $validated): void
    {
        $limit = array_key_exists('cash_limit_minor', $validated) ? $validated['cash_limit_minor'] : $city->getAttribute('cash_limit_minor');
        $warning = array_key_exists('cash_warning_minor', $validated) ? $validated['cash_warning_minor'] : $city->getAttribute('cash_warning_minor');

        if ($limit !== null && $warning !== null && (int) $warning > (int) $limit) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'cash_warning_minor' => [__('The warning amount must not be above the cash limit.')],
            ]);
        }
    }

    private function city(string $publicId): City
    {
        return City::where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Drivers\Fleets;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Driver;
use App\Models\FleetMember;
use App\Models\FleetPartner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Fleet partners in the admin console (docs/fleet/README.md): the courier
 * companies, their fleet portal logins, and which drivers work for them.
 * Everything needs the fleet permission; an administrator limited to cities
 * sees and changes only fleets in those cities.
 */
final class FleetPartnerController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(private readonly Fleets $fleets) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFleetManage);

        $fleets = $this->inAdminCities(FleetPartner::query(), 'city_id')
            ->with('city:id,public_id,name')
            ->withCount(['drivers', 'drivers as online_drivers_count' => fn ($q) => $q->where('availability', 'online'), 'members'])
            ->orderBy('name')->get()
            // TastyLife's own company first, then working companies, suspended last.
            ->sortBy(fn (FleetPartner $f): string => ($f->isTastyLife() ? '0' : ($f->getAttribute('status') === 'suspended' ? '2' : '1')).mb_strtolower((string) $f->getAttribute('name')));

        return ApiResponse::data($fleets->map(fn (FleetPartner $f): array => $this->summary($f))->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFleetManage);
        $validated = $request->validate($this->rules(creating: true) + [
            'owner_name' => ['required', 'string', 'max:120'],
            'owner_email' => ['required', 'email', 'max:190'],
        ]);

        $city = City::query()->where('public_id', $validated['city_id'])->first();
        if ($city === null || ($this->adminCityIds() !== null && ! in_array((int) $city->id, $this->adminCityIds(), true))) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['city_id' => [__('Choose a city.')]]);
        }

        $fleet = $this->fleets->create($validated, $request->user());
        $owner = $this->fleets->addMember($fleet, $validated['owner_name'], $validated['owner_email'], FleetMember::OWNER, $request->user());

        return ApiResponse::data($this->detail($fleet->fresh()) + ['invitation_sent' => $owner['invitation_sent']], status: 201);
    }

    public function show(Request $request, string $fleet): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFleetManage);

        return ApiResponse::data($this->detail($this->find($fleet)));
    }

    public function update(Request $request, string $fleet): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFleetManage);
        $validated = $request->validate($this->rules(creating: false));

        return ApiResponse::data($this->detail($this->fleets->update($this->find($fleet), $validated, $request->user())));
    }

    public function suspend(Request $request, string $fleet): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFleetManage);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return ApiResponse::data($this->detail($this->fleets->suspend($this->find($fleet), $validated['reason'], $request->user())));
    }

    public function reactivate(Request $request, string $fleet): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFleetManage);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return ApiResponse::data($this->detail($this->fleets->reactivate($this->find($fleet), $validated['reason'], $request->user())));
    }

    public function addMember(Request $request, string $fleet): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFleetManage);
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'role' => ['required', Rule::in(FleetMember::ROLES)],
        ]);

        $result = $this->fleets->addMember($this->find($fleet), $validated['name'], $validated['email'], $validated['role'], $request->user());

        return ApiResponse::data(['id' => $result['member']->id, 'invitation_sent' => $result['invitation_sent']], status: 201);
    }

    public function removeMember(Request $request, string $fleet, int $member): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFleetManage);
        $model = FleetMember::query()->where('fleet_partner_id', $this->find($fleet)->id)->whereKey($member)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $this->fleets->removeMember($model, $request->user());

        return ApiResponse::noContent();
    }

    /** Move a driver to this fleet, or (fleet "tastylife") back to TastyLife's own drivers. */
    public function assignDriver(Request $request, string $fleet): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFleetManage);
        $validated = $request->validate([
            'driver_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $target = $fleet === 'tastylife' ? null : $this->find($fleet);
        $driver = $this->inAdminCities(Driver::query(), 'city_id')->where('public_id', $validated['driver_id'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $driver = $this->fleets->assignDriver($driver, $target, $validated['reason'], $request->user());

        return ApiResponse::data(['driver_id' => $driver->public_id, 'managed_by' => $driver->managed_by, 'fleet_id' => $target?->public_id]);
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return array_filter([
            'name' => [$required, 'string', 'min:2', 'max:120'],
            'city_id' => $creating ? ['required', 'uuid'] : null,
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:32'],
            'contact_email' => ['nullable', 'email', 'max:190'],
            'require_shift' => ['sometimes', 'boolean'],
        ]);
    }

    private function find(string $publicId): FleetPartner
    {
        return $this->inAdminCities(FleetPartner::query(), 'city_id')->where('public_id', $publicId)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /** @return array<string, mixed> */
    private function summary(FleetPartner $f): array
    {
        return [
            'id' => $f->public_id,
            'name' => $f->name,
            'city' => ['id' => $f->city?->public_id, 'name' => $f->city?->name],
            'status' => $f->status,
            'require_shift' => (bool) $f->require_shift,
            'contact_name' => $f->contact_name,
            'contact_phone' => $f->contact_phone,
            'contact_email' => $f->contact_email,
            'is_tastylife' => $f->isTastyLife(),
            // TastyLife Logistics' drivers are TastyLife's own, not linked to it, so they are counted through the portal's rule.
            'drivers' => $f->isTastyLife() ? Driver::query()->inFleet($f)->count() : (int) ($f->getAttribute('drivers_count') ?? 0),
            'online_drivers' => $f->isTastyLife() ? Driver::query()->inFleet($f)->where('availability', 'online')->count() : (int) ($f->getAttribute('online_drivers_count') ?? 0),
            'members' => (int) ($f->getAttribute('members_count') ?? 0),
            'created_at' => $f->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(FleetPartner $f): array
    {
        $f->load(['city:id,public_id,name', 'members.user:id,name,email,last_login_at'])
            ->loadCount(['drivers', 'drivers as online_drivers_count' => fn ($q) => $q->where('availability', 'online'), 'members']);

        $drivers = Driver::query()->inFleet($f)->with(['user:id,name', 'activeVehicle'])->orderBy('id')->get();

        return $this->summary($f) + [
            'suspended_reason' => $f->suspended_reason,
            'members_list' => $f->members->map(fn (FleetMember $m): array => [
                'id' => $m->id,
                'name' => $m->user?->name,
                'email' => $m->user?->email,
                'role' => $m->role,
                'last_login_at' => $m->user?->getAttribute('last_login_at')?->toIso8601String(),
            ])->values()->all(),
            'drivers_list' => $drivers->map(fn (Driver $d): array => [
                'id' => $d->public_id,
                'name' => $d->user?->name,
                'kyc_status' => $d->kyc_status->value,
                'availability' => $d->availability,
                'paused' => $d->getAttribute('fleet_paused_at') !== null,
                'vehicle_type' => $d->activeVehicle?->type?->value,
            ])->values()->all(),
        ];
    }
}

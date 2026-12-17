<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Fleet;

use App\Application\Drivers\Fleets;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\FleetMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The fleet portal's own account: who is signed in, for which fleet, and
 * (for the owner) the fleet's team (docs/fleet/README.md).
 */
final class FleetAccountController extends Controller
{
    public function __construct(private readonly Fleets $fleets) {}

    public function me(Request $request): JsonResponse
    {
        /** @var FleetMember $member */
        $member = $request->attributes->get('fleet_member');
        $fleet = $member->fleet;
        $city = $fleet?->city;

        return ApiResponse::data([
            'user' => ['name' => $request->user()?->name, 'email' => $request->user()?->email],
            'role' => $member->role,
            'fleet' => [
                'id' => $fleet?->public_id,
                'name' => $fleet?->name,
                'require_shift' => (bool) $fleet?->require_shift,
                'drivers' => $fleet?->drivers()->count() ?? 0,
            ],
            'city' => [
                'name' => $city?->name,
                'timezone' => $city?->getAttribute('timezone'),
                'currency' => $city?->getAttribute('currency'),
            ],
        ]);
    }

    public function members(Request $request): JsonResponse
    {
        $fleetId = (int) $request->attributes->get('fleet_id');

        $members = FleetMember::query()->where('fleet_partner_id', $fleetId)->with('user:id,name,email,last_login_at')->orderBy('id')->get();

        return ApiResponse::data($members->map(fn (FleetMember $m): array => $this->member($m))->values()->all());
    }

    public function addMember(Request $request): JsonResponse
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'role' => ['required', Rule::in([FleetMember::OWNER, FleetMember::DISPATCHER])],
        ]);

        /** @var FleetMember $me */
        $me = $request->attributes->get('fleet_member');
        $result = $this->fleets->addMember($me->fleet, $validated['name'], $validated['email'], $validated['role'], $request->user());

        return ApiResponse::data($this->member($result['member']->load('user')) + ['invitation_sent' => $result['invitation_sent']], status: 201);
    }

    public function removeMember(Request $request, int $member): JsonResponse
    {
        $target = FleetMember::query()->where('fleet_partner_id', (int) $request->attributes->get('fleet_id'))->whereKey($member)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        if ((int) $target->user_id === (int) $request->user()?->id) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['member' => [__('You cannot remove yourself.')]]);
        }

        $this->fleets->removeMember($target, $request->user());

        return ApiResponse::noContent();
    }

    /** @return array<string, mixed> */
    private function member(FleetMember $m): array
    {
        return [
            'id' => $m->id,
            'name' => $m->user?->name,
            'email' => $m->user?->email,
            'role' => $m->role,
            'last_login_at' => $m->user?->getAttribute('last_login_at')?->toIso8601String(),
        ];
    }
}

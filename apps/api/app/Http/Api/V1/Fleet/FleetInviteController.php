<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Fleet;

use App\Application\Drivers\DriverDocuments;
use App\Application\Drivers\Fleets;
use App\Domain\Drivers\VehicleType;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\FleetDriverInvite;
use App\Models\FleetMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Adding a driver from the logistics portal (portal redesign, Dec 2026).
 *
 * The company gives the driver's name, phone and vehicle. Someone already
 * signed up with that number joins at once; otherwise they join the moment
 * they sign up in the driver app with it. The company can also send the
 * driver's papers for one of its drivers, which TastyLife still checks.
 */
final class FleetInviteController extends Controller
{
    public function __construct(private readonly Fleets $fleets) {}

    /** Drivers added who have not signed up yet. */
    public function index(Request $request): JsonResponse
    {
        $rows = FleetDriverInvite::query()->where('fleet_partner_id', (int) $request->attributes->get('fleet_id'))
            ->whereNull('joined_at')->whereNull('cancelled_at')->orderByDesc('id')->limit(200)->get();

        return ApiResponse::data($rows->map(fn (FleetDriverInvite $i): array => self::present($i))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['required', 'string', 'max:32'],
            'vehicle_type' => ['required', Rule::enum(VehicleType::class)],
            'plate' => ['nullable', 'string', 'max:20'],
            'language' => ['nullable', Rule::in(Fleets::INVITE_LANGUAGES)],
            // "Send invite" texts the app link at once; "Save without sending" does not.
            'send_sms' => ['sometimes', 'boolean'],
        ]);
        /** @var FleetMember $member */
        $member = $request->attributes->get('fleet_member');

        $result = $this->fleets->addDriver($member->fleet, $validated, $request->user());

        if ($result['driver'] !== null) {
            return ApiResponse::data(['joined' => true, 'driver_id' => $result['driver']->public_id, 'name' => $result['driver']->user?->name], status: 201);
        }
        $sms = ($validated['send_sms'] ?? false) && $result['invite'] !== null
            ? $this->fleets->sendInviteSms((int) $member->fleet_partner_id, (string) $result['invite']->getAttribute('public_id'), $request->user())
            : 'not_sent';

        return ApiResponse::data(['joined' => false, 'sms' => $sms, 'invite' => self::present($result['invite']?->fresh())], status: 201);
    }

    /** Text the app link to a driver saved without sending. */
    public function send(Request $request, string $invite): JsonResponse
    {
        $sms = $this->fleets->sendInviteSms((int) $request->attributes->get('fleet_id'), $invite, $request->user());

        return ApiResponse::data(['sms' => $sms]);
    }

    public function destroy(Request $request, string $invite): JsonResponse
    {
        $this->fleets->cancelInvite((int) $request->attributes->get('fleet_id'), $invite, $request->user());

        return ApiResponse::noContent();
    }

    /** The company sends a paper for one of its own drivers. */
    public function document(Request $request, string $driver, DriverDocuments $documents): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(DriverDocuments::TYPES)],
            'file' => ['required', 'file', 'mimetypes:image/jpeg,image/png,application/pdf', 'max:8192'],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after:today'],
        ]);
        $model = $this->fleets->driverOf((int) $request->attributes->get('fleet_id'), $driver);
        $document = $documents->upload($model, $validated['type'], $validated['file'], $validated['expires_on'] ?? null);

        return ApiResponse::data([
            'id' => $document->getAttribute('public_id'),
            'type' => $document->getAttribute('type'),
            'status' => $document->getAttribute('status'),
        ], status: 201);
    }

    /** @return array<string, mixed> */
    private static function present(?FleetDriverInvite $invite): array
    {
        return $invite === null ? [] : [
            'id' => (string) $invite->getAttribute('public_id'),
            'name' => (string) $invite->getAttribute('name'),
            'phone' => (string) $invite->getAttribute('phone'),
            'vehicle_type' => (string) $invite->getAttribute('vehicle_type'),
            'plate' => $invite->getAttribute('plate'),
            'added_at' => $invite->getAttribute('created_at')?->toIso8601String(),
            'language' => $invite->getAttribute('language'),
            'sms_sent_at' => $invite->getAttribute('sms_sent_at')?->toIso8601String(),
        ];
    }
}

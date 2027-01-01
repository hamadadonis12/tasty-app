<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Application\Accounts\PasswordSetup;
use App\Application\Audit\AuditLogger;
use App\Application\Realtime\EventBus;
use App\Domain\Accounts\Role;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Drivers\FleetRoster;
use App\Domain\Drivers\KycStatus;
use App\Domain\Providers\SmsSender;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\City;
use App\Models\Driver;
use App\Models\DriverShift;
use App\Models\FleetDriverInvite;
use App\Models\FleetMember;
use App\Models\FleetPartner;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fleet partners: courier companies whose own drivers deliver TastyLife
 * orders (docs/fleet/README.md).
 *
 * TastyLife creates a fleet and its first login in the admin console, and
 * decides which approved drivers work for it. The fleet's people run their
 * drivers in the fleet portal: they may bring in drivers who signed up in
 * the driver app and are still waiting for approval, pause and resume their
 * own drivers, and let a driver go. A fleet never takes an approved
 * TastyLife driver by itself, and never decides a driver's KYC.
 *
 * Every change is audited. A suspended fleet's drivers get no orders
 * (Driver::worksForDispatch) and its people cannot use the portal.
 */
final class Fleets implements FleetRoster
{
    /** The languages the app link can be texted in. */
    public const INVITE_LANGUAGES = ['fr', 'en', 'ln', 'sw', 'lua'];

    /** A driver who left a fleet: no orders until TastyLife decides. */
    public const UNASSIGNED = 'unassigned';

    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  array{name: string, city_id: string, contact_name?: ?string, contact_phone?: ?string, contact_email?: ?string, require_shift?: bool}  $data */
    public function create(array $data, User $actor): FleetPartner
    {
        $city = City::query()->where('public_id', $data['city_id'])->firstOr(fn () => throw DomainException::of(ErrorCode::ValidationFailed, [
            'city_id' => [__('Choose a city.')],
        ]));

        $this->refuseDuplicateName((int) $city->id, $data['name']);

        return DB::transaction(function () use ($data, $city, $actor): FleetPartner {
            $fleet = FleetPartner::create([
                'name' => trim($data['name']),
                'city_id' => $city->id,
                'contact_name' => $data['contact_name'] ?? null,
                'contact_phone' => $data['contact_phone'] ?? null,
                'contact_email' => isset($data['contact_email']) ? mb_strtolower($data['contact_email']) : null,
                'require_shift' => (bool) ($data['require_shift'] ?? false),
                'created_by' => $actor->id,
            ]);

            $this->audit->record('fleet.created', $fleet, $actor, after: ['name' => $fleet->name, 'city' => $city->name]);

            return $fleet;
        });
    }

    /** @param  array{name?: string, contact_name?: ?string, contact_phone?: ?string, contact_email?: ?string, require_shift?: bool}  $data */
    public function update(FleetPartner $fleet, array $data, User $actor): FleetPartner
    {
        if (isset($data['name'])) {
            $this->refuseDuplicateName((int) $fleet->city_id, $data['name'], (int) $fleet->id);
            $data['name'] = trim($data['name']);
        }
        if (array_key_exists('contact_email', $data) && $data['contact_email'] !== null) {
            $data['contact_email'] = mb_strtolower($data['contact_email']);
        }

        $before = $fleet->only(array_keys($data));
        $fleet->fill($data)->save();
        $this->audit->record('fleet.updated', $fleet, $actor, before: $before, after: $fleet->only(array_keys($data)));

        return $fleet;
    }

    public function suspend(FleetPartner $fleet, string $reason, User $actor): FleetPartner
    {
        $fleet->forceFill(['status' => 'suspended', 'suspended_reason' => $reason, 'suspended_at' => now()])->save();
        $this->audit->record('fleet.suspended', $fleet, $actor, $reason);

        return $fleet;
    }

    public function reactivate(FleetPartner $fleet, string $reason, User $actor): FleetPartner
    {
        $fleet->forceFill(['status' => 'active', 'suspended_reason' => null, 'suspended_at' => null])->save();
        $this->audit->record('fleet.reactivated', $fleet, $actor, $reason);

        return $fleet;
    }

    /**
     * Give someone a fleet portal login (an owner or a dispatcher). A new
     * account gets an email to set its password; an existing login may join
     * only if it is a fleet manager without a fleet.
     *
     * @return array{member: FleetMember, invitation_sent: bool}
     */
    public function addMember(FleetPartner $fleet, string $name, string $email, string $role, User $actor): array
    {
        $email = mb_strtolower(trim($email));

        $member = DB::transaction(function () use ($fleet, $name, $email, $role, $actor): FleetMember {
            $user = User::query()->where('email', $email)->first();

            if ($user !== null && (! $user->hasRole(Role::FleetManager->value) || FleetMember::query()->where('user_id', $user->id)->exists())) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'email' => [__('This email already has a TastyLife account. Use another email.')],
                ]);
            }

            if ($user === null) {
                $user = User::create([
                    'name' => trim($name),
                    'email' => $email,
                    // Unusable until the invitation is accepted.
                    'password' => Str::random(48),
                ]);
                $user->assignRole(Role::FleetManager->value);
            }

            $member = FleetMember::create([
                'fleet_partner_id' => $fleet->id,
                'user_id' => $user->id,
                'role' => $role,
            ]);

            $this->audit->record('fleet.member.added', $member, $actor, after: ['email' => $email, 'role' => $role, 'fleet' => $fleet->name]);

            return $member;
        });

        // After the commit: a failed email never undoes the login.
        $sent = app(PasswordSetup::class)->invite($member->user, $actor);

        return ['member' => $member, 'invitation_sent' => $sent];
    }

    /**
     * Take a login off the fleet. Its sessions end at once. The fleet's last
     * owner stays, so there is always someone who can manage the team.
     */
    public function changeRole(FleetMember $member, string $role, User $actor): void
    {
        if ($member->isOwner() && $role !== FleetMember::OWNER
            && FleetMember::query()->where('fleet_partner_id', $member->fleet_partner_id)->where('role', FleetMember::OWNER)->count() === 1) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'member' => [__('A delivery company always keeps one owner. Add another owner first.')],
            ]);
        }
        $before = (string) $member->getAttribute('role');
        $member->forceFill(['role' => $role])->save();
        $this->audit->record('fleet.member.role_changed', $member, $actor, before: ['role' => $before], after: ['role' => $role]);
    }

    public function removeMember(FleetMember $member, User $actor): void
    {
        if ($member->isOwner() && FleetMember::query()->where('fleet_partner_id', $member->fleet_partner_id)->where('role', FleetMember::OWNER)->count() === 1) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'member' => [__('A delivery company always keeps one owner. Add another owner first.')],
            ]);
        }

        DB::transaction(function () use ($member, $actor): void {
            $user = $member->user;
            $member->delete();
            $user?->tokens()->delete();
            $this->audit->record('fleet.member.removed', $member, $actor, before: ['email' => $user?->email, 'role' => $member->role]);
        });
    }

    /**
     * TastyLife moves a driver to a fleet, or (null) back to TastyLife's own
     * drivers. Not while the driver is carrying an order.
     */
    public function assignDriver(Driver $driver, ?FleetPartner $fleet, string $reason, User $actor): Driver
    {
        // TastyLife Logistics runs TastyLife's own drivers: moving a driver there moves them back to TastyLife.
        if ($fleet?->isTastyLife() === true) {
            $fleet = null;
        }

        if ($fleet !== null && (int) $fleet->city_id !== (int) $driver->getAttribute('city_id')) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'fleet_id' => [__('The driver works in another city than this company.')],
            ]);
        }

        $this->refuseWhileDelivering($driver);
        $before = ['managed_by' => $driver->managed_by, 'fleet_partner_id' => $driver->getAttribute('fleet_partner_id')];
        $oldFleet = $driver->company()?->id;

        DB::transaction(function () use ($driver, $fleet, $oldFleet, $actor, $reason, $before): void {
            $driver->forceFill([
                'managed_by' => $fleet === null ? 'tastylife' : 'fleet',
                'fleet_partner_id' => $fleet?->id,
                'fleet_paused_at' => null,
                'fleet_paused_reason' => null,
            ])->save();

            $newFleet = $fleet?->id ?? $driver->company()?->id;
            $cancelled = (int) $oldFleet !== (int) $newFleet
                ? $this->cancelShiftsWith($driver, $oldFleet === null ? null : (int) $oldFleet, $actor)
                : 0;

            $this->audit->record('fleet.driver.assigned', $driver, $actor, $reason, $before, [
                'managed_by' => $driver->managed_by,
                'fleet' => $fleet?->name,
                'shifts_cancelled' => $cancelled,
            ]);
        });

        return $driver;
    }

    /**
     * The fleet brings in a driver it recruited: someone who signed up in
     * the driver app and is still waiting for TastyLife's approval, and who
     * works for nobody yet. TastyLife still checks their papers.
     */
    public function claimNewDriver(FleetPartner $fleet, string $phone, User $actor): Driver
    {
        $number = PhoneNumber::tryParse($phone);
        $user = $number === null ? null : User::wherePhone($number->e164)->first();
        $driver = $user === null ? null : Driver::query()->where('user_id', $user->id)->first();

        if ($driver === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'phone' => [__('No driver signed up with this number. Ask them to sign up in the TastyLife Driver app first.')],
            ]);
        }

        if ($fleet->isTastyLife() && $driver->getAttribute('fleet_partner_id') === null && $driver->isTastyManaged()) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'phone' => [__('This driver is already in your company.')],
            ]);
        }

        if ($driver->getAttribute('fleet_partner_id') !== null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'phone' => [(int) $driver->getAttribute('fleet_partner_id') === (int) $fleet->id
                    ? __('This driver is already in your company.')
                    : __('This driver works for another delivery company.')],
            ]);
        }

        if ($driver->kyc_status !== KycStatus::Pending || (int) $driver->getAttribute('city_id') !== (int) $fleet->city_id) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'phone' => [__('Only new drivers waiting for approval in your city can be added here. Ask TastyLife to move an approved driver to your company.')],
            ]);
        }

        $driver->forceFill($this->joinAttributes($fleet))->save();
        $this->audit->record('fleet.driver.claimed', $driver, $actor, after: ['fleet' => $fleet->name]);

        return $driver;
    }

    /** The fleet stops sending one of its drivers orders, for now. */
    public function pause(Driver $driver, string $reason, User $actor): Driver
    {
        $driver->forceFill(['fleet_paused_at' => now(), 'fleet_paused_reason' => $reason])->save();
        $this->audit->record('fleet.driver.paused', $driver, $actor, $reason);
        $this->tell($driver, EventBus::translatable('Your company paused you: :reason'), ['reason' => $reason], 'fleet.paused');

        return $driver;
    }

    public function resume(Driver $driver, User $actor): Driver
    {
        $driver->forceFill(['fleet_paused_at' => null, 'fleet_paused_reason' => null])->save();
        $this->audit->record('fleet.driver.resumed', $driver, $actor);
        $this->tell($driver, EventBus::translatable('Your company resumed you. You can take orders again.'), [], 'fleet.resumed');

        return $driver;
    }

    /**
     * The driver no longer works for the fleet. They get no orders until
     * TastyLife moves them to its own drivers or to another fleet.
     */
    public function release(Driver $driver, string $reason, User $actor): Driver
    {
        if ($driver->getAttribute('fleet_partner_id') === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'driver' => [__('A TastyLife driver can only be let go from the admin.')],
            ]);
        }

        $this->refuseWhileDelivering($driver);
        $fleetId = $driver->getAttribute('fleet_partner_id');
        $fleetName = (string) ($driver->fleetPartner?->getAttribute('name') ?? '');

        DB::transaction(function () use ($driver, $fleetId, $actor, $reason): void {
            $driver->forceFill([
                'managed_by' => self::UNASSIGNED,
                'fleet_partner_id' => null,
                'fleet_paused_at' => null,
                'fleet_paused_reason' => null,
                'availability' => 'offline',
            ])->save();

            $cancelled = $this->cancelShiftsWith($driver, $fleetId === null ? null : (int) $fleetId, $actor);

            $this->audit->record('fleet.driver.released', $driver, $actor, $reason, ['fleet_partner_id' => $fleetId], ['shifts_cancelled' => $cancelled]);
        });

        if ($fleetName !== '') {
            app(EventBus::class)->notify((int) $driver->user_id, 'driver', [EventBus::translatable(':fleet'), EventBus::translatable('You no longer work for :fleet.')],
                ['fleet' => $fleetName], ['type' => 'fleet.released']);
        }

        return $driver;
    }

    /**
     * A line in the driver's app inbox and a push, titled with the company's name.
     *
     * @param  array<string, string>  $replace
     */
    private function tell(Driver $driver, string $message, array $replace, string $type): void
    {
        $fleet = $driver->company();
        if ($fleet === null) {
            return;
        }
        app(EventBus::class)->notify((int) $driver->user_id, 'driver', [EventBus::translatable(':fleet'), $message],
            ['fleet' => (string) $fleet->getAttribute('name')] + $replace, ['type' => $type]);
    }

    /** The fleet a portal login runs, with its role, or null. */
    public function membershipOf(User $user): ?FleetMember
    {
        return FleetMember::query()->where('user_id', $user->id)->with('fleet.city')->first();
    }

    /** One of the fleet's own drivers, or not found. */
    // --- Adding a driver who has no app yet (portal redesign, Dec 2026) --------

    /**
     * The fleet adds a driver by name, phone and vehicle. Someone already
     * signed up with that number is brought in at once (claimNewDriver's
     * rules); otherwise the details wait, and the driver joins the fleet the
     * moment they sign up in the driver app with that number.
     *
     * @param  array{name: string, phone: string, vehicle_type: string, plate?: ?string}  $data
     * @return array{driver: ?Driver, invite: ?FleetDriverInvite}
     */
    public function addDriver(FleetPartner $fleet, array $data, User $actor): array
    {
        $number = PhoneNumber::tryParse($data['phone']) ?? throw DomainException::of(ErrorCode::ValidationFailed, [
            'phone' => [__('Enter a phone number we can reach, like 081 234 5678.')],
        ]);

        if (User::wherePhone($number->e164)->exists()) {
            return ['driver' => $this->claimNewDriver($fleet, $number->e164, $actor), 'invite' => null];
        }

        return DB::transaction(function () use ($fleet, $data, $number, $actor): array {
            $open = FleetDriverInvite::query()->where('phone', $number->e164)
                ->whereNull('joined_at')->whereNull('cancelled_at')->lockForUpdate()->first();
            if ($open !== null) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'phone' => [(int) $open->getAttribute('fleet_partner_id') === (int) $fleet->id
                        ? __('You already added this driver. They join as soon as they sign up in the driver app.')
                        : __('Another delivery company already added this driver.')],
                ]);
            }

            $invite = FleetDriverInvite::create([
                'fleet_partner_id' => $fleet->id,
                'phone' => $number->e164,
                'name' => trim($data['name']),
                'vehicle_type' => $data['vehicle_type'],
                'plate' => isset($data['plate']) && trim((string) $data['plate']) !== '' ? mb_strtoupper(trim((string) $data['plate'])) : null,
                'invited_by' => $actor->id,
                'language' => isset($data['language']) && in_array($data['language'], self::INVITE_LANGUAGES, true) ? $data['language'] : 'fr',
            ]);
            $this->audit->record('fleet.driver.invited', $fleet, $actor, after: ['name' => $invite->getAttribute('name')]);

            return ['driver' => null, 'invite' => $invite];
        });
    }

    /**
     * Text the driver the company added a link to the driver app, in the
     * language the company picked (logistics portal redesign). Never claims
     * a text went when no SMS provider is set up.
     *
     * @return 'sent'|'not_configured'|'failed'
     */
    public function sendInviteSms(int $fleetId, string $invitePublicId, User $actor): string
    {
        $invite = FleetDriverInvite::query()->where('fleet_partner_id', $fleetId)->where('public_id', $invitePublicId)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        if (! $invite->isOpen()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['invite' => [__('This driver already joined, or was already taken off the list.')]]);
        }
        $sms = app(SmsSender::class);
        if (! $sms->isConfigured()) {
            return 'not_configured';
        }

        $language = (string) ($invite->getAttribute('language') ?? 'fr');
        $link = (string) (config('client_config.apps.driver.android.store_url') ?? config('app.url'));
        $text = __(':fleet added you as a driver on TastyLife. Install the TastyLife Driver app and sign up with this number: :link', [
            'fleet' => (string) $invite->fleet?->getAttribute('name'),
            'link' => $link,
        ], $language);
        $result = $sms->send((string) $invite->getAttribute('phone'), $text);
        if (! $result['delivered'] && ! $result['simulated']) {
            return 'failed';
        }
        $invite->forceFill(['sms_sent_at' => now()])->save();
        $this->audit->record('fleet.driver.invite_texted', $invite->fleet, $actor, after: ['name' => $invite->getAttribute('name')]);

        return 'sent';
    }

    /** The fleet takes back a driver it added who has not signed up yet. */
    public function cancelInvite(int $fleetId, string $invitePublicId, User $actor): void
    {
        $invite = FleetDriverInvite::query()->where('fleet_partner_id', $fleetId)->where('public_id', $invitePublicId)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        if (! $invite->isOpen()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['invite' => [__('This driver already joined, or was already taken off the list.')]]);
        }
        $invite->forceFill(['cancelled_at' => now()])->save();
        $this->audit->record('fleet.driver.invite_cancelled', $invite->fleet, $actor, after: ['name' => $invite->getAttribute('name')]);
    }

    /**
     * Called when a driver signs up: a fleet waiting for this phone number
     * gets them, in the fleet's city. A suspended fleet does not.
     */
    public function joinFromInvite(Driver $driver, string $phoneE164): ?FleetPartner
    {
        $invite = FleetDriverInvite::query()->where('phone', $phoneE164)
            ->whereNull('joined_at')->whereNull('cancelled_at')->lockForUpdate()->first();
        $fleet = $invite?->fleet;
        if ($invite === null || $fleet === null || $fleet->getAttribute('status') !== 'active' || $driver->getAttribute('fleet_partner_id') !== null) {
            return null;
        }

        $driver->forceFill($this->joinAttributes($fleet) + ['city_id' => $fleet->getAttribute('city_id')])->save();
        $invite->forceFill(['driver_id' => $driver->id, 'joined_at' => now()])->save();
        $this->audit->record('fleet.driver.joined_from_invite', $driver, null, after: ['fleet' => $fleet->getAttribute('name')]);

        return $fleet;
    }

    public function driverOf(int $fleetId, string $driverPublicId): Driver
    {
        return Driver::query()->inFleet($fleetId)->where('public_id', $driverPublicId)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    public function driverIdIn(int $fleetId, string $driverPublicId): ?int
    {
        $id = Driver::query()->inFleet($fleetId)->where('public_id', $driverPublicId)->value('id');

        return $id === null ? null : (int) $id;
    }

    public function fleetIdOf(string $fleetPublicId): ?int
    {
        $id = FleetPartner::query()->where('public_id', $fleetPublicId)->value('id');

        return $id === null ? null : (int) $id;
    }

    public function tellDriver(int $driverId, string $message, array $replace, string $type): void
    {
        $driver = Driver::query()->find($driverId);
        if ($driver !== null) {
            $this->tell($driver, $message, $replace, $type);
        }
    }

    public function fleetIdOfDriver(int $driverId): ?int
    {
        $id = Driver::query()->find($driverId)?->company()?->id;

        return $id === null ? null : (int) $id;
    }

    /**
     * A driver who leaves a fleet keeps none of its shifts: every booked shift
     * with that fleet that has not ended yet is cancelled (one under way ends
     * now). Otherwise the fleet's board would still count them, and the
     * driver could get offers as that fleet's driver. Returns how many.
     */
    private function cancelShiftsWith(Driver $driver, ?int $fleetId, User $actor): int
    {
        if ($fleetId === null) {
            return 0;
        }

        return DriverShift::query()
            ->where('driver_id', $driver->id)
            ->where('fleet_partner_id', $fleetId)
            ->where('status', 'booked')
            ->where('ends_at', '>', now())
            ->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'updated_at' => now()]);
    }

    /**
     * What joining a company sets on the driver: a delivery company's drivers
     * are its own; TastyLife Logistics' drivers stay TastyLife's.
     *
     * @return array<string, mixed>
     */
    private function joinAttributes(FleetPartner $fleet): array
    {
        return $fleet->isTastyLife()
            ? ['managed_by' => 'tastylife', 'fleet_partner_id' => null]
            : ['managed_by' => 'fleet', 'fleet_partner_id' => $fleet->id];
    }

    private function refuseWhileDelivering(Driver $driver): void
    {
        if ($driver->hasActiveDelivery()) {
            throw DomainException::of(ErrorCode::DriverHasActiveDelivery, [], __('The driver is carrying an order. Try again when it is delivered.'));
        }
    }

    private function refuseDuplicateName(int $cityId, string $name, ?int $except = null): void
    {
        $taken = FleetPartner::query()->where('city_id', $cityId)->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))->exists();

        if ($taken) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['name' => [__('A delivery company with this name already works in this city.')]]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Application\Accounts;

use App\Application\Audit\AuditLogger;
use App\Application\Monitoring\SentEmails;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Mail\AdminAccessDecided;
use App\Mail\AdminAccessLink;
use App\Mail\AdminAccessWaiting;
use App\Models\AdminAccessRequest;
use App\Models\User;
use App\Support\Security\ContactMask;
use App\Support\Security\NetworkRange;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Request access": an administrator at an address that is not allowed asks
 * to be let in (docs/ops/admin-vpn.md).
 *
 *   1. They give their email on the "not allowed" page. Whether or not it is
 *      an administrator's, the page answers the same, so nobody can use it to
 *      find out who the administrators are.
 *   2. If it is an active administrator's, they are emailed a one-time link
 *      that works for 15 minutes, from the same address only.
 *   3. Opening it confirms the request, and only then are the administrators
 *      who decide told (email, and a notice in the console). Asking first and
 *      telling them straight away would let anyone who knows an
 *      administrator's email put "Marie asks for access" in front of them,
 *      from the stranger's own address.
 *   4. One of them approves it for 24 hours, 7 days or for good - that single
 *      address joins the list - or denies it. Not the person who asked.
 *
 * Every step is in the audit trail.
 */
final class AdminAccessRequests
{
    /** Approval lengths the console offers, in hours; null is "permanently". */
    public const DURATIONS = ['24h' => 24, '7d' => 168, 'permanent' => null];

    /** Links one account may be sent per hour, whatever the address. */
    private const LINKS_PER_HOUR = 3;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AdminNetwork $network,
    ) {}

    /**
     * Step 1-2. Says nothing either way; run from the queue, so the answer
     * takes the same time whether or not the email is an administrator's.
     */
    public function ask(string $email, string $address, ?string $userAgent): void
    {
        $address = NetworkRange::address($address);

        if ($address === null) {
            return;
        }

        $user = User::whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();

        if ($user === null || ! $user->isAdmin() || $user->isSuspended() || $user->isDeleted()) {
            $this->audit->record(
                action: 'admin_network.access_request_unmatched',
                after: ['email' => ContactMask::email(mb_strtolower(trim($email))), 'address' => $address],
            );

            return;
        }

        // An inbox is not flooded however many addresses ask for it.
        if (RateLimiter::tooManyAttempts('admin-access-link:'.$user->id, self::LINKS_PER_HOUR)) {
            $this->audit->record(action: 'admin_network.access_request_throttled', subject: $user, after: ['address' => $address]);

            return;
        }
        RateLimiter::hit('admin-access-link:'.$user->id, 3600);

        if (! PasswordSetup::mailCanDeliver()) {
            return;
        }

        $token = Str::random(48);
        $minutes = (int) config('admin_network.link_minutes', 15);

        $request = DB::transaction(function () use ($user, $address, $userAgent, $token, $minutes): AdminAccessRequest {
            // An earlier link for the same person and address stops working.
            AdminAccessRequest::query()
                ->where('user_id', $user->id)
                ->where('ip_address', $address)
                ->where('status', AdminAccessRequest::UNCONFIRMED)
                ->update(['status' => AdminAccessRequest::EXPIRED, 'token_hash' => null, 'updated_at' => now()]);

            $request = AdminAccessRequest::create([
                'user_id' => $user->id,
                'ip_address' => $address,
                'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 255),
                'token_hash' => hash('sha256', $token),
                'token_expires_at' => now()->addMinutes($minutes),
                'status' => AdminAccessRequest::UNCONFIRMED,
            ]);

            $this->audit->record(
                action: 'admin_network.access_requested',
                subject: $request,
                actor: null,
                after: ['user' => $user->public_id, 'address' => $address],
            );

            return $request;
        });

        $this->send($user->email, new AdminAccessLink(
            name: (string) $user->name,
            address: $address,
            link: config('services.portals.admin_url').'/_access/confirm?'.http_build_query(['token' => $token]),
            minutes: $minutes,
        ), $request);
    }

    /** The request a link belongs to, while the link still works. */
    public function forLink(string $token): ?AdminAccessRequest
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }

        return AdminAccessRequest::query()
            ->with('user')
            ->where('token_hash', hash('sha256', $token))
            ->where('status', AdminAccessRequest::UNCONFIRMED)
            ->where('token_expires_at', '>', now())
            ->first();
    }

    /**
     * Step 3: the link was opened. From the address that asked only: the
     * link proves the mailbox, the address proves it is the same person.
     *
     * @throws DomainException when the link no longer works or the address differs
     */
    public function confirm(string $token, string $address): AdminAccessRequest
    {
        $request = $this->forLink($token);

        if ($request === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'token' => [__('This link has expired or has already been used. Ask again from the page that said your address is not allowed.')],
            ]);
        }

        if (NetworkRange::address($address) !== $request->ip_address) {
            $this->audit->record(
                action: 'admin_network.access_confirm_wrong_address',
                subject: $request,
                after: ['asked_from' => $request->ip_address, 'opened_from' => NetworkRange::address($address)],
            );

            throw DomainException::of(ErrorCode::ValidationFailed, [
                'token' => [__('Open this link on the same network you asked from (:address).', ['address' => $request->ip_address])],
            ]);
        }

        DB::transaction(function () use ($request): void {
            $request->forceFill([
                'status' => AdminAccessRequest::WAITING,
                'confirmed_at' => now(),
                'token_hash' => null,
            ])->save();

            $this->audit->record(
                action: 'admin_network.access_confirmed',
                subject: $request,
                actor: $request->user,
                after: ['address' => $request->ip_address],
            );
        });

        foreach ($this->deciders($request->user) as $decider) {
            $this->send($decider->email, new AdminAccessWaiting(
                name: (string) $decider->name,
                requester: (string) $request->user->name,
                requesterEmail: (string) $request->user->email,
                address: $request->ip_address,
                link: config('services.portals.admin_url').'/network',
            ), $request);
        }

        return $request;
    }

    /**
     * Step 4: let that one address in, for a while or for good.
     *
     * @param  string  $duration  a key of DURATIONS
     */
    public function approve(AdminAccessRequest $request, string $duration, User $by): AdminAccessRequest
    {
        $this->decidable($request, $by);

        if (! array_key_exists($duration, self::DURATIONS)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['duration' => [__('Choose how long to allow it.')]]);
        }

        $hours = self::DURATIONS[$duration];
        $until = $hours === null ? null : Carbon::now()->addHours($hours);
        $range = (string) NetworkRange::normalise($request->ip_address);

        DB::transaction(function () use ($request, $by, $until, $range, $duration): void {
            $this->network->record(
                range: $range,
                label: mb_substr(__('Access request: :name (:email)', ['name' => $request->user->name, 'email' => $request->user->email]), 0, 160),
                source: 'request',
                expiresAt: $until,
                by: $by,
                requestId: $request->id,
            );

            $request->forceFill([
                'status' => AdminAccessRequest::APPROVED,
                'decided_by' => $by->id,
                'decided_at' => now(),
            ])->save();

            $this->audit->record(
                action: 'admin_network.access_approved',
                subject: $request,
                actor: $by,
                after: ['address' => $request->ip_address, 'for' => $duration, 'until' => $until?->toIso8601String()],
            );
        });

        $this->send($request->user->email, new AdminAccessDecided(
            name: (string) $request->user->name,
            address: $request->ip_address,
            approved: true,
            until: $until?->format('Y-m-d H:i'),
            reason: null,
        ), $request);

        return $request->refresh();
    }

    public function deny(AdminAccessRequest $request, ?string $reason, User $by): AdminAccessRequest
    {
        $this->decidable($request, $by);

        DB::transaction(function () use ($request, $by, $reason): void {
            $request->forceFill([
                'status' => AdminAccessRequest::DENIED,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_reason' => $reason,
            ])->save();

            $this->audit->record(
                action: 'admin_network.access_denied',
                subject: $request,
                actor: $by,
                reason: $reason,
                after: ['address' => $request->ip_address],
            );
        });

        $this->send($request->user->email, new AdminAccessDecided(
            name: (string) $request->user->name,
            address: $request->ip_address,
            approved: false,
            until: null,
            reason: $reason,
        ), $request);

        return $request->refresh();
    }

    /**
     * Links nobody opened in time, and confirmed requests nobody decided on
     * within a day, stop.
     */
    public function expireStale(): int
    {
        $links = AdminAccessRequest::query()
            ->where('status', AdminAccessRequest::UNCONFIRMED)
            ->where('token_expires_at', '<=', now())
            ->update(['status' => AdminAccessRequest::EXPIRED, 'token_hash' => null, 'updated_at' => now()]);

        $waiting = AdminAccessRequest::query()
            ->where('status', AdminAccessRequest::WAITING)
            ->where('confirmed_at', '<=', now()->subHours((int) config('admin_network.request_hours', 24)))
            ->update(['status' => AdminAccessRequest::EXPIRED, 'updated_at' => now()]);

        return $links + $waiting;
    }

    /** Confirmed requests waiting for a decision. */
    public function waitingCount(): int
    {
        return AdminAccessRequest::query()
            ->where('status', AdminAccessRequest::WAITING)
            ->where('confirmed_at', '>', now()->subHours((int) config('admin_network.request_hours', 24)))
            ->count();
    }

    /**
     * The administrators who decide: active accounts holding the network
     * permission (through the administrator role or given it), except the
     * person who asked.
     *
     * @return Collection<int, User>
     */
    public function deciders(?User $except = null): Collection
    {
        return User::permission(Permission::AdminNetworkManage->value)
            ->whereNull('suspended_at')
            ->whereNull('account_deleted_at')
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except?->getKey()))
            ->whereHas('roles', fn ($r) => $r->where('name', Role::TastyLifeAdmin->value))
            ->get()
            ->filter(fn (User $u): bool => $u->email !== '')
            ->values();
    }

    private function decidable(AdminAccessRequest $request, User $by): void
    {
        if ($request->user_id === $by->id) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('Another administrator has to decide on your own request.'));
        }

        $stale = $request->confirmed_at === null
            || $request->confirmed_at->lte(now()->subHours((int) config('admin_network.request_hours', 24)));

        if ($request->status !== AdminAccessRequest::WAITING || $stale) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'request' => [__('This request is no longer waiting for a decision.')],
            ]);
        }
    }

    private function send(string $to, Mailable $mail, AdminAccessRequest $request): void
    {
        try {
            Mail::to($to)->queue($mail);
        } catch (Throwable $e) {
            Log::warning('An admin access email could not be sent.', [
                'request' => $request->public_id,
                'error' => $e->getMessage(),
            ]);
            app(SentEmails::class)->failed($to, SentEmails::kindOf($mail::class), method_exists($mail, 'subjectForLog') ? $mail->subjectForLog() : '', $e);
        }
    }
}

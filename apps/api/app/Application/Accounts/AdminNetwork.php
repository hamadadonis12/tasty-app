<?php

declare(strict_types=1);

namespace App\Application\Accounts;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\AdminNetworkAllowance;
use App\Models\User;
use App\Support\Security\NetworkRange;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Which network addresses may use the admin console (docs/ops/admin-vpn.md).
 *
 * Three sources, any one of which lets an address in:
 *   - the fixed addresses of the server's settings (ADMIN_ALLOWED_IPS), the
 *     same list Caddy reads;
 *   - the admin VPN's range (ADMIN_VPN_RANGE), always;
 *   - the addresses added in the console or approved after "Request
 *     access", each until its end date.
 *
 * The third list is read from the cache (Redis on the server) and the cache
 * is cleared by every change, so a change applies to the next request, at
 * Caddy and here, without restarting anything. An entry past its end date
 * stops counting at that moment, whether or not the cache or the scheduled
 * clean-up has caught up: each cached entry carries its end date.
 *
 * With no fixed addresses set at all the check is off, as on a laptop; the
 * server always sets them (deploy/compose.yml, deploy/release.sh).
 */
final class AdminNetwork
{
    private const CACHE_KEY = 'admin-network:allowances:v1';

    public function __construct(private readonly AuditLogger $audit) {}

    public function enforced(): bool
    {
        return $this->fixedRanges() !== [];
    }

    /** @return list<string> */
    public function fixedRanges(): array
    {
        return NetworkRange::parseList((string) config('admin_network.fixed'));
    }

    public function vpnRange(): ?string
    {
        $range = NetworkRange::normalise((string) config('admin_network.vpn_range'));

        return $range;
    }

    /** Whether this address may use the admin console now. */
    public function allows(?string $address): bool
    {
        if (! $this->enforced()) {
            return true;
        }

        $address = $address === null ? null : NetworkRange::address($address);

        if ($address === null) {
            return false;
        }

        $now = Carbon::now()->getTimestamp();
        $ranges = $this->fixedRanges();

        if ($this->vpnRange() !== null) {
            $ranges[] = $this->vpnRange();
        }

        foreach ($this->cachedAllowances() as [$range, $until]) {
            if ($until === null || $until > $now) {
                $ranges[] = $range;
            }
        }

        foreach ($ranges as $range) {
            if (NetworkRange::contains($range, $address)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Allow an address or range, from the console.
     *
     * @throws DomainException when it is not a range, or wider than the
     *                         console may allow
     */
    public function add(string $input, string $label, ?Carbon $expiresAt, User $by): AdminNetworkAllowance
    {
        $range = NetworkRange::normalise($input);

        if ($range === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'cidr' => [__('Enter an address such as 203.0.113.7, or a range such as 203.0.113.0/24.')],
            ]);
        }

        $family = NetworkRange::family($range) === 4 ? 'ipv4' : 'ipv6';
        $widest = (int) config("admin_network.widest_prefix.{$family}");

        if (NetworkRange::prefix($range) < $widest) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'cidr' => [__('This range is too wide to add here (the widest is /:prefix). Wider ranges are a server setting (ADMIN_ALLOWED_IPS).', ['prefix' => $widest])],
            ]);
        }

        return $this->record($range, $label, 'manual', $expiresAt, $by);
    }

    /**
     * An entry, written in the same transaction as its audit entry. Used by
     * the console, an approved request and the VPN's own entry.
     */
    public function record(string $range, string $label, string $source, ?Carbon $expiresAt, ?User $by, ?int $requestId = null): AdminNetworkAllowance
    {
        $allowance = DB::transaction(function () use ($range, $label, $source, $expiresAt, $by, $requestId): AdminNetworkAllowance {
            $allowance = AdminNetworkAllowance::create([
                'cidr' => $range,
                'label' => $label,
                'source' => $source,
                'added_by' => $by?->id,
                'access_request_id' => $requestId,
                'expires_at' => $expiresAt,
            ]);

            $this->audit->record(
                action: 'admin_network.allowance_added',
                subject: $allowance,
                actor: $by,
                after: [
                    'cidr' => $range,
                    'label' => $label,
                    'source' => $source,
                    'expires_at' => $expiresAt?->toIso8601String(),
                ],
            );

            return $allowance;
        });

        $this->forget();

        return $allowance;
    }

    /**
     * Stop allowing an entry.
     *
     * Refused, so it cannot happen by accident, when the entry is the last
     * one that holds the VPN's range, or when it is what lets the person
     * removing it in right now: either would lock people out of the console
     * with no way back but the server's settings.
     */
    public function remove(AdminNetworkAllowance $allowance, User $by, ?string $reason, ?string $byAddress): void
    {
        if (! $allowance->isInForce()) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'allowance' => [__('This entry is no longer in force.')],
            ]);
        }

        $vpn = $this->vpnRange();

        if ($vpn !== null && NetworkRange::covers($allowance->cidr, $vpn)) {
            $others = AdminNetworkAllowance::query()->inForce()->whereKeyNot($allowance->getKey())->pluck('cidr')
                ->filter(fn (string $cidr): bool => NetworkRange::covers($cidr, $vpn));

            if ($others->isEmpty()) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'allowance' => [__('This is the last entry for the admin VPN (:range); it cannot be removed. Take people off the VPN instead (docs/ops/admin-vpn.md).', ['range' => $vpn])],
                ]);
            }
        }

        if ($byAddress !== null && $this->allows($byAddress) && ! $this->allowsWithout($byAddress, $allowance)) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'allowance' => [__('This entry is what lets you in from your current address (:address). Removing it would lock you out.', ['address' => $byAddress])],
            ]);
        }

        DB::transaction(function () use ($allowance, $by, $reason): void {
            $allowance->forceFill([
                'revoked_at' => now(),
                'revoked_by' => $by->id,
                'revoke_reason' => $reason,
            ])->save();

            $this->audit->record(
                action: 'admin_network.allowance_removed',
                subject: $allowance,
                actor: $by,
                reason: $reason,
                before: ['cidr' => $allowance->cidr, 'label' => $allowance->label, 'source' => $allowance->source],
            );
        });

        $this->forget();
    }

    /**
     * End the entries whose end date has passed. The address check already
     * ignores them; this records it, so the list and the audit trail say so.
     */
    public function endExpired(): int
    {
        $ended = 0;

        AdminNetworkAllowance::query()
            ->whereNull('revoked_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->each(function (AdminNetworkAllowance $allowance) use (&$ended): void {
                DB::transaction(function () use ($allowance): void {
                    $allowance->forceFill([
                        'revoked_at' => $allowance->expires_at,
                        'revoke_reason' => 'Ended on its end date.',
                    ])->save();

                    $this->audit->record(
                        action: 'admin_network.allowance_expired',
                        subject: $allowance,
                        before: ['cidr' => $allowance->cidr, 'label' => $allowance->label, 'source' => $allowance->source],
                    );
                });
                $ended++;
            });

        if ($ended > 0) {
            $this->forget();
        }

        return $ended;
    }

    /**
     * The VPN's range as an entry of its own, so it shows in the console's
     * list and the VPN keeps working even if ADMIN_VPN_RANGE is later taken
     * out of the settings. Added on deploy (DatabaseSeeder) when missing.
     */
    public function ensureVpnEntry(): ?AdminNetworkAllowance
    {
        $vpn = $this->vpnRange();

        if ($vpn === null) {
            return null;
        }

        $covering = AdminNetworkAllowance::query()->inForce()->get()
            ->first(fn (AdminNetworkAllowance $a): bool => NetworkRange::covers($a->cidr, $vpn));

        return $covering ?? $this->record($vpn, 'Admin VPN', 'vpn', null, null);
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function allowsWithout(string $address, AdminNetworkAllowance $without): bool
    {
        $address = NetworkRange::address($address);

        if ($address === null) {
            return false;
        }

        $ranges = $this->fixedRanges();
        if ($this->vpnRange() !== null) {
            $ranges[] = $this->vpnRange();
        }

        $others = AdminNetworkAllowance::query()->inForce()->whereKeyNot($without->getKey())->pluck('cidr')->all();

        foreach ([...$ranges, ...$others] as $range) {
            if (NetworkRange::contains((string) $range, $address)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{0: string, 1: int|null}> range and end (Unix time) of each entry in force */
    private function cachedAllowances(): array
    {
        /** @var list<array{0: string, 1: int|null}> */
        return Cache::remember(self::CACHE_KEY, (int) config('admin_network.cache_seconds', 300), fn (): array => AdminNetworkAllowance::query()
            ->inForce()
            ->get(['cidr', 'expires_at'])
            ->map(fn (AdminNetworkAllowance $a): array => [$a->cidr, $a->expires_at?->getTimestamp()])
            ->values()
            ->all());
    }
}

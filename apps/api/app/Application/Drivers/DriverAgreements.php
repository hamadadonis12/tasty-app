<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Driver;
use App\Models\DriverAgreement;
use App\Models\DriverAgreementAcceptance;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The terms drivers work under, and who accepted which version (tracker
 * G-121).
 *
 * Only customers accepted terms before. Now an administrator writes a
 * version and publishes it; the newest published version is the one in
 * force, and a driver must have accepted it before going online. Publishing
 * a new version asks every driver to accept again: they are asked the next
 * time they go online, and the app shows the new text as soon as it sees it.
 * Each acceptance keeps when, from which address and on which phone.
 */
final class DriverAgreements
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** The version in force, or null while none has ever been published. */
    public function inForce(): ?DriverAgreement
    {
        return DriverAgreement::query()->published()->orderByDesc('published_at')->orderByDesc('id')->first();
    }

    public function acceptanceOf(Driver $driver, DriverAgreement $agreement): ?DriverAgreementAcceptance
    {
        return DriverAgreementAcceptance::query()
            ->where('driver_id', $driver->id)
            ->where('driver_agreement_id', $agreement->id)
            ->first();
    }

    /** The newest version this driver accepted, if any. */
    public function lastAccepted(Driver $driver): ?DriverAgreementAcceptance
    {
        return DriverAgreementAcceptance::query()
            ->where('driver_id', $driver->id)
            ->with('agreement')
            ->orderByDesc('accepted_at')
            ->orderByDesc('id')
            ->first();
    }

    /** True when there are terms in force that this driver has not accepted. */
    public function mustAccept(Driver $driver): bool
    {
        $agreement = $this->inForce();

        return $agreement !== null && $this->acceptanceOf($driver, $agreement) === null;
    }

    /**
     * The driver accepts the version they were shown.
     *
     * The version is sent back so that a driver who read version 3 while
     * version 4 was being published does not accept 4 unseen: they are told
     * to read it again. Accepting twice is harmless.
     */
    public function accept(Driver $driver, string $version, ?string $ip, ?string $userAgent, ?string $deviceId): DriverAgreementAcceptance
    {
        $agreement = $this->inForce();

        if ($agreement === null) {
            throw DomainException::of(ErrorCode::NotFound, [], __('There are no driver terms to accept yet.'));
        }

        if ($agreement->version !== $version) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'version' => [__('The terms were updated while you were reading them. Read the new version and accept it.')],
                'current_version' => $agreement->version,
            ]);
        }

        $existing = $this->acceptanceOf($driver, $agreement);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($driver, $agreement, $ip, $userAgent, $deviceId): DriverAgreementAcceptance {
                $acceptance = DriverAgreementAcceptance::create([
                    'driver_id' => $driver->id,
                    'driver_agreement_id' => $agreement->id,
                    'accepted_at' => now(),
                    'ip_address' => $ip,
                    'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 255),
                    'device_id' => $deviceId === null ? null : mb_substr($deviceId, 0, 100),
                ]);

                $this->audit->record('driver.agreement.accepted', $driver, User::query()->find($driver->user_id), after: [
                    'version' => $agreement->version,
                ]);

                return $acceptance;
            });
        } catch (UniqueConstraintViolationException) {
            // The same tap sent twice at once.
            return $this->acceptanceOf($driver, $agreement) ?? throw DomainException::of(ErrorCode::ServerError);
        }
    }

    /** A new version, not yet in force. */
    public function draft(User $actor, string $version, string $title, string $body, string $language): DriverAgreement
    {
        $version = trim($version);

        if (DriverAgreement::query()->where('version', $version)->exists()) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'version' => [__('This version name is already used.')],
            ]);
        }

        return DB::transaction(function () use ($actor, $version, $title, $body, $language): DriverAgreement {
            $agreement = DriverAgreement::create([
                'version' => $version,
                'title' => trim($title),
                'body' => trim($body),
                'language' => $language,
                'created_by_user_id' => $actor->id,
            ]);

            $this->audit->record('driver.agreement.drafted', $agreement, $actor, after: ['version' => $version]);

            return $agreement;
        });
    }

    /**
     * Put a version in force. From now on a driver who has not accepted it
     * cannot go online. Published versions are never changed: a correction
     * is a new version.
     */
    public function publish(DriverAgreement $agreement, User $actor): DriverAgreement
    {
        return DB::transaction(function () use ($agreement, $actor): DriverAgreement {
            $locked = DriverAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();

            if ($locked->isPublished()) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'version' => [__('This version is already published.')],
                ]);
            }

            $previous = $this->inForce();

            $locked->forceFill(['published_at' => now(), 'published_by_user_id' => $actor->id])->save();

            $this->audit->record('driver.agreement.published', $locked, $actor,
                before: ['version_in_force' => $previous?->version],
                after: ['version_in_force' => $locked->version],
            );

            return $locked;
        });
    }
}

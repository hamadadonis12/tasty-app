<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Application\Audit\AuditLogger;
use App\Application\Realtime\EventBus;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\RestaurantContractAccepted;
use App\Models\Restaurant;
use App\Models\RestaurantContract;
use App\Models\RestaurantContractAcceptance;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The contract restaurants work under, and who accepted which version
 * (close-out A5), on the model of the driver agreement (G-121).
 *
 * An administrator writes a version - the text, TastyLife's commission rate
 * and the payout terms - and publishes it. A version is for every
 * restaurant, or for one restaurant whose terms were negotiated. The
 * version in force for a restaurant is its own newest published one if it
 * has any, otherwise the newest published general one.
 *
 * The owner accepts it in the portal; each acceptance keeps who, when and
 * from which address. Publishing a new version asks the restaurants it
 * covers to accept again (they are told by email). A restaurant cannot go
 * live without having accepted the version in force; one already live keeps
 * working, and is shown the new version until it accepts.
 *
 * Accepting a version also sets the commission rule settlements apply
 * (Settlements\Commission::onContractAccepted, close-out): from that
 * moment the rule in force takes the contract's rate. Finance can still add
 * rules on the finance page; a rule finance scheduled for later is left
 * alone and the difference is written to the audit log for finance.
 */
final class RestaurantContracts
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** The version in force for this restaurant, or null while none is published. */
    public function inForce(Restaurant $restaurant): ?RestaurantContract
    {
        return RestaurantContract::query()->published()
            ->where('restaurant_id', $restaurant->id)
            ->orderByDesc('published_at')->orderByDesc('id')
            ->first()
            ?? RestaurantContract::query()->published()
                ->whereNull('restaurant_id')
                ->orderByDesc('published_at')->orderByDesc('id')
                ->first();
    }

    public function acceptanceOf(Restaurant $restaurant, RestaurantContract $contract): ?RestaurantContractAcceptance
    {
        return RestaurantContractAcceptance::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('restaurant_contract_id', $contract->id)
            ->first();
    }

    /** The newest version this restaurant accepted, if any. */
    public function lastAccepted(Restaurant $restaurant): ?RestaurantContractAcceptance
    {
        return RestaurantContractAcceptance::query()
            ->where('restaurant_id', $restaurant->id)
            ->with('contract')
            ->orderByDesc('accepted_at')->orderByDesc('id')
            ->first();
    }

    /**
     * True when the version in force is not accepted - or when no contract
     * has been published yet: a restaurant cannot go live on no contract.
     */
    public function mustAccept(Restaurant $restaurant): bool
    {
        $contract = $this->inForce($restaurant);

        return $contract === null || $this->acceptanceOf($restaurant, $contract) === null;
    }

    /**
     * The owner accepts the version they were shown. The version is sent
     * back so that an owner who read version 3 while version 4 was being
     * published does not accept 4 unseen. Accepting twice is harmless.
     */
    public function accept(Restaurant $restaurant, User $owner, string $version, ?string $ip, ?string $userAgent): RestaurantContractAcceptance
    {
        $contract = $this->inForce($restaurant);

        if ($contract === null) {
            throw DomainException::of(ErrorCode::NotFound, [], __('There is no contract to accept yet. TastyLife will publish it soon.'));
        }

        if ($contract->version !== $version) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'version' => [__('The contract was updated while you were reading it. Read the new version and accept it.')],
                'current_version' => $contract->version,
            ]);
        }

        $existing = $this->acceptanceOf($restaurant, $contract);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($restaurant, $owner, $contract, $ip, $userAgent): RestaurantContractAcceptance {
                $acceptance = RestaurantContractAcceptance::create([
                    'restaurant_id' => $restaurant->id,
                    'restaurant_contract_id' => $contract->id,
                    'accepted_by_user_id' => $owner->id,
                    'accepted_at' => now(),
                    'ip_address' => $ip,
                    'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 255),
                ]);

                $this->audit->record('restaurant.contract.accepted', $restaurant, $owner, after: [
                    'version' => $contract->version,
                    'commission_bps' => $contract->commission_bps,
                ]);

                // Payments brings the commission rule in line (close-out).
                event(new RestaurantContractAccepted((int) $restaurant->id, (string) $contract->version, (int) $contract->commission_bps));

                return $acceptance;
            });
        } catch (UniqueConstraintViolationException) {
            // The same click sent twice at once.
            return $this->acceptanceOf($restaurant, $contract) ?? throw DomainException::of(ErrorCode::ServerError);
        }
    }

    /**
     * A new version, not yet in force.
     *
     * @param  array{version: string, title: string, body: string, commission_bps: int, payout_terms: string, language?: string}  $input
     */
    public function draft(User $actor, array $input, ?Restaurant $restaurant = null): RestaurantContract
    {
        $version = trim($input['version']);

        if (RestaurantContract::query()->where('version', $version)->exists()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['version' => [__('This version name is already used.')]]);
        }

        if ($input['commission_bps'] < 0 || $input['commission_bps'] > 10000) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['commission_bps' => [__('The commission is between 0% and 100%.')]]);
        }

        return DB::transaction(function () use ($actor, $input, $version, $restaurant): RestaurantContract {
            $contract = RestaurantContract::create([
                'restaurant_id' => $restaurant?->id,
                'version' => $version,
                'title' => trim($input['title']),
                'body' => trim($input['body']),
                'commission_bps' => $input['commission_bps'],
                'payout_terms' => trim($input['payout_terms']),
                'language' => $input['language'] ?? 'fr',
                'created_by_user_id' => $actor->id,
            ]);

            $this->audit->record('restaurant.contract.drafted', $contract, $actor, after: [
                'version' => $version,
                'restaurant' => $restaurant?->name,
                'commission_bps' => $contract->commission_bps,
            ]);

            return $contract;
        });
    }

    /**
     * Put a version in force. Published versions are never changed: a
     * correction is a new version. The owners it covers are told by email.
     */
    public function publish(RestaurantContract $contract, User $actor, RestaurantKyc $kyc): RestaurantContract
    {
        $published = DB::transaction(function () use ($contract, $actor): RestaurantContract {
            $locked = RestaurantContract::query()->whereKey($contract->id)->lockForUpdate()->firstOrFail();

            if ($locked->isPublished()) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['version' => [__('This version is already published.')]]);
            }

            $locked->forceFill(['published_at' => now(), 'published_by_user_id' => $actor->id])->save();

            $this->audit->record('restaurant.contract.published', $locked, $actor, after: [
                'version' => $locked->version,
                'restaurant_id' => $locked->restaurant_id,
            ]);

            return $locked;
        });

        // Everyone the new version now applies to: the one restaurant, or
        // every restaurant not closed that has no negotiated contract.
        Restaurant::query()
            ->where('status', '!=', RestaurantStatus::Closed->value)
            ->when(
                $published->restaurant_id !== null,
                fn ($q) => $q->whereKey($published->restaurant_id),
                fn ($q) => $q->whereNotExists(fn ($sub) => $sub->from('restaurant_contracts')
                    ->whereColumn('restaurant_contracts.restaurant_id', 'restaurants.id')
                    ->whereNotNull('published_at')),
            )
            ->orderBy('id')
            ->lazyById(200)
            ->each(fn (Restaurant $restaurant) => $kyc->notifyOwners($restaurant, EventBus::translatable('A new TastyLife contract to accept'), [
                EventBus::translatable('TastyLife has published version :version of the contract for :restaurant.'),
                EventBus::translatable('Read it and accept it on the Compliance page.'),
            ], ['version' => $published->version]));

        return $published;
    }

    /** @return array<string, mixed> */
    public static function present(RestaurantContract $contract, bool $withBody = true): array
    {
        return [
            'id' => $contract->public_id,
            'version' => $contract->version,
            'title' => $contract->title,
            'commission_bps' => $contract->commission_bps,
            'payout_terms' => $contract->payout_terms,
            'language' => $contract->language,
            'restaurant_id' => $contract->restaurant?->public_id,
            'restaurant_name' => $contract->restaurant?->name,
            'status' => $contract->isPublished() ? 'published' : 'draft',
            'published_at' => $contract->published_at?->toIso8601String(),
            'created_at' => $contract->created_at?->toIso8601String(),
        ] + ($withBody ? ['body' => $contract->body] : []);
    }
}

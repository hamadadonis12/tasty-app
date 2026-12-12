<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Privacy;

use App\Application\Privacy\Consents;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A person's privacy choices (close-out A6), for the customer app, the
 * driver app and the restaurant portal. Each route says which kind of
 * account it serves; the person must hold that role.
 *
 * Only their own choices: no route takes a user id.
 */
final class ConsentController extends Controller
{
    public function __construct(private readonly Consents $consents) {}

    /**
     * Each choice with its current answer, and every answer given before.
     * `answered: false` means the person has never been asked: the app asks
     * at the right moment (analytics on first launch, marketing after the
     * first order).
     */
    public function show(Request $request): JsonResponse
    {
        $subject = $this->subject($request);

        return ApiResponse::data($this->payload($request->user(), $subject));
    }

    /**
     * Give or withdraw one or more choices. Only changes are recorded.
     * `source` says where the person answered.
     */
    public function update(Request $request): JsonResponse
    {
        $subject = $this->subject($request);

        $validated = $request->validate([
            'consents' => ['required', 'array', 'min:1', 'max:'.count(Consents::PURPOSES)],
            'consents.*.purpose' => ['required', 'string', Rule::in(Consents::BY_SUBJECT[$subject]), 'distinct'],
            'consents.*.given' => ['required', 'boolean'],
            'source' => ['required', Rule::in(Consents::SOURCES)],
        ]);

        $answers = [];
        foreach ($validated['consents'] as $answer) {
            $answers[(string) $answer['purpose']] = (bool) $answer['given'];
        }

        $this->consents->record($request->user(), $subject, $answers, $validated['source'], $request->ip());

        return ApiResponse::data($this->payload($request->user(), $subject));
    }

    /** @return array<string, mixed> */
    private function payload(User $user, string $subject): array
    {
        return [
            'consents' => $this->consents->current($user, $subject),
            'history' => $this->consents->history($user),
        ];
    }

    private function subject(Request $request): string
    {
        $subject = (string) $request->route()?->defaults['subject'];
        $user = $request->user();

        $allowed = $user instanceof User && match ($subject) {
            'customer' => $user->hasRole(Role::Customer->value),
            'driver' => $user->hasRole(Role::Driver->value),
            'owner' => $user->hasAnyRole([Role::RestaurantOwner->value, Role::RestaurantStaff->value]),
            default => false,
        };

        if (! $allowed) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        return $subject;
    }
}

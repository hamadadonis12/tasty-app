<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Auth;

use App\Application\Accounts\SignInSessions;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Signed-in devices (enterprise gaps B4): the phones this account is signed
 * in on, signing one out, and "sign out all other devices". The same for the
 * customer and the driver app; each route names its app.
 */
final class SessionController extends Controller
{
    public function __construct(private readonly SignInSessions $sessions) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::data($this->sessions->list($this->user($request), self::current($request)));
    }

    public function destroy(Request $request, string $session): JsonResponse
    {
        if (! ctype_digit($session) || ! $this->sessions->revoke($this->user($request), (int) $session, self::current($request))) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return ApiResponse::noContent();
    }

    public function signOutOthers(Request $request): JsonResponse
    {
        return ApiResponse::data([
            /**
             * How many other devices were signed out.
             *
             * @var int
             */
            'signed_out' => $this->sessions->revokeOthers($this->user($request), self::current($request)),
        ]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw DomainException::of(ErrorCode::Unauthenticated);
        }

        return $user;
    }

    private static function current(Request $request): ?int
    {
        $token = $request->user()?->currentAccessToken();

        return $token instanceof PersonalAccessToken ? (int) $token->getKey() : null;
    }
}

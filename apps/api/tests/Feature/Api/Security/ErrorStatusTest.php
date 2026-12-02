<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Refusals that are not server faults must not be reported as one.
 *
 * Each of these fell through to the catch-all and left as a 500: a client was
 * told to retry something that would fail identically, and the error log
 * filled with entries that were not errors.
 */
final class ErrorStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::get('_probe/csrf', fn () => throw new TokenMismatchException);
            Route::get('_probe/too-large', fn () => throw new PostTooLargeException);
            Route::get('_probe/maintenance', fn () => throw new HttpException(503));
            Route::get('_probe/denied', fn () => Gate::authorize('nobody-has-this'));
        });
    }

    #[Test]
    public function an_expired_portal_session_is_419(): void
    {
        $this->getJson('/api/v1/_probe/csrf')
            ->assertStatus(419)
            ->assertJsonPath('error.code', 'CSRF_TOKEN_MISMATCH');
    }

    #[Test]
    public function an_oversized_upload_is_413(): void
    {
        $this->getJson('/api/v1/_probe/too-large')
            ->assertStatus(413)
            ->assertJsonPath('error.code', 'PAYLOAD_TOO_LARGE');
    }

    #[Test]
    public function maintenance_is_503(): void
    {
        $this->getJson('/api/v1/_probe/maintenance')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'MAINTENANCE');
    }

    #[Test]
    public function a_policy_denial_is_403_not_500(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/v1/_probe/denied')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }
}

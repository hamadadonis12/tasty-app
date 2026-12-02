<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\IdempotencyKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A second request with the same key while the first is still running
 * (audit G-147). It used to be let through, so the same write ran twice at
 * once - two payment prompts for one order.
 */
final class IdempotencyInFlightTest extends TestCase
{
    use RefreshDatabase;

    private int $runs = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['idempotency.wait_seconds' => 0.3]);

        Route::post('/api/v1/_test/idempotent-write', function () {
            $this->runs++;

            return response()->json(['data' => ['run' => $this->runs]], 201);
        })->middleware(['api', 'auth:sanctum', 'idempotency']);
    }

    #[Test]
    public function a_request_still_running_is_not_run_a_second_time(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/v1/_test/idempotent-write', ['a' => 1])->assertCreated();

        // As if the first were still running: recorded, no answer yet.
        IdempotencyKey::where('key', 'k1')->update(['completed_at' => null, 'response_status' => null, 'response_body' => null]);

        $this->actingAs($user)->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/v1/_test/idempotent-write', ['a' => 1])
            ->assertStatus(409)
            ->assertHeader('Retry-After', '2')
            ->assertJsonPath('error.code', 'REQUEST_IN_PROGRESS');

        $this->assertSame(1, $this->runs);
    }

    #[Test]
    public function a_request_that_died_long_ago_does_not_hold_the_key_forever(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withHeader('Idempotency-Key', 'k2')
            ->postJson('/api/v1/_test/idempotent-write', ['a' => 1])->assertCreated();

        IdempotencyKey::where('key', 'k2')->update([
            'completed_at' => null, 'response_status' => null, 'response_body' => null,
            'created_at' => now()->subMinutes(10),
        ]);

        $this->actingAs($user)->withHeader('Idempotency-Key', 'k2')
            ->postJson('/api/v1/_test/idempotent-write', ['a' => 1])->assertCreated();

        $this->assertSame(2, $this->runs);
    }

    #[Test]
    public function a_finished_request_is_replayed_not_rerun(): void
    {
        $user = User::factory()->create();

        foreach ([1, 2] as $_) {
            $this->actingAs($user)->withHeader('Idempotency-Key', 'k3')
                ->postJson('/api/v1/_test/idempotent-write', ['a' => 1])
                ->assertCreated()->assertJsonPath('data.run', 1);
        }

        $this->assertSame(1, $this->runs);
    }
}

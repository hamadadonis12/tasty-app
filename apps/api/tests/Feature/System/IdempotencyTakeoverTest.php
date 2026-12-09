<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\IdempotencyKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Review F5: taking over an idempotency key whose request died.
 *
 * A record more than two minutes old with no answer belongs to a request
 * that died mid-flight. The retry that takes it over must claim it first, so
 * two retries arriving together do not both run the write, and must store
 * its answer, so the key is not stuck for ever.
 */
final class IdempotencyTakeoverTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $writes = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['idempotency.wait_seconds' => 0.3, 'idempotency.abandoned_after_seconds' => 120]);

        Route::middleware(['auth:sanctum', 'idempotency'])->post('/api/v1/_test/take-off', function () {
            $this->writes++;

            return response()->json(['data' => ['writes' => $this->writes]], 201);
        });

        $this->user = User::factory()->create();
    }

    /** The record a request left behind when it died, $ageSeconds ago. */
    private function abandoned(string $key, int $ageSeconds = 300): IdempotencyKey
    {
        // The middleware's own fingerprint of this request.
        $hash = hash('sha256', 'POST|api/v1/_test/take-off|'.json_encode(['item' => 'a']));

        $record = IdempotencyKey::create([
            'key' => $key, 'user_id' => $this->user->id, 'endpoint' => 'api/v1/_test/take-off', 'request_hash' => $hash,
        ]);
        DB::table('idempotency_keys')->where('id', $record->id)->update(['created_at' => now()->subSeconds($ageSeconds)]);

        return $record;
    }

    private function send(string $key)
    {
        return $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/_test/take-off', ['item' => 'a'], ['Idempotency-Key' => $key]);
    }

    #[Test]
    public function review_f5_the_retry_that_takes_over_stores_its_answer_and_later_retries_replay_it(): void
    {
        $record = $this->abandoned('dead-1');

        $this->send('dead-1')->assertCreated()->assertJsonPath('data.writes', 1);

        $this->assertNotNull($record->fresh()->completed_at);

        // The next retry gets the stored answer; the write does not run again.
        $this->send('dead-1')->assertCreated()->assertHeader('Idempotent-Replay', 'true')->assertJsonPath('data.writes', 1);
        $this->assertSame(1, $this->writes);
    }

    #[Test]
    public function review_f5_a_retry_that_loses_the_claim_does_not_run_the_write(): void
    {
        $record = $this->abandoned('dead-2');

        // Another retry claims the key between this one's read and its claim.
        $done = false;
        IdempotencyKey::retrieved(function (IdempotencyKey $read) use ($record, &$done): void {
            if (! $done && $read->getKey() === $record->getKey()) {
                $done = true;
                DB::table('idempotency_keys')->where('id', $record->id)->update(['created_at' => now()]);
            }
        });

        $this->send('dead-2')->assertStatus(409)->assertJsonPath('error.code', 'REQUEST_IN_PROGRESS');

        $this->assertSame(0, $this->writes);
    }

    #[Test]
    public function review_f5_a_recent_unanswered_key_is_not_taken_over(): void
    {
        $this->abandoned('busy-1', ageSeconds: 10);

        $this->send('busy-1')->assertStatus(409)->assertJsonPath('error.code', 'REQUEST_IN_PROGRESS');

        $this->assertSame(0, $this->writes);
    }
}

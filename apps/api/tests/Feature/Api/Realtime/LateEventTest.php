<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Realtime;

use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An event committed after a higher id was already read is still delivered
 * (audit G-140).
 */
final class LateEventTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00', 'UTC'));
        config(['realtime.poll_settle_seconds' => 30]);

        $this->restaurant = Restaurant::factory()->create();
        $this->owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $this->owner->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function an_event_committed_late_with_a_lower_id_is_not_skipped(): void
    {
        $this->event(1000, now()->subMinute());
        // A later transaction commits first...
        $this->event(1002, now());

        $first = $this->poll(999);
        $this->assertSame([1000, 1002], array_column($first['events'], 'id'));
        // ...so the cursor stops before the unsettled row, not at 1002.
        $this->assertSame(1000, $first['cursor']);
        $this->assertFalse($first['has_more']);

        // ...and then the slower one commits, with the lower id.
        $this->travel(2)->seconds();
        $this->event(1001, now()->subSeconds(3));

        $second = $this->poll($first['cursor']);
        $this->assertSame([1001, 1002], array_column($second['events'], 'id'));
        $this->assertSame(1000, $second['cursor']);

        // Once settled, the cursor moves past both and nothing repeats.
        $this->travel(31)->seconds();
        $third = $this->poll($second['cursor']);
        $this->assertSame(1002, $third['cursor']);
        $this->assertSame([], $this->poll($third['cursor'])['events']);
    }

    #[Test]
    public function settled_events_move_the_cursor_at_once(): void
    {
        $this->event(2000, now()->subMinutes(2));
        $this->event(2001, now()->subMinute());

        $page = $this->poll(1999);

        $this->assertSame(2001, $page['cursor']);
        $this->assertSame([], $this->poll(2001)['events']);
    }

    private function event(int $id, Carbon $at): void
    {
        DB::table('realtime_events')->insert([
            'id' => $id,
            'event_id' => (string) Str::uuid(),
            'type' => 'order.changed',
            'audience_type' => 'restaurant',
            'audience_id' => $this->restaurant->id,
            'payload' => json_encode(['order_id' => (string) Str::uuid()]),
            'created_at' => $at,
        ]);
    }

    /** @return array{events: list<array{id: int}>, cursor: int, has_more: bool} */
    private function poll(int $since): array
    {
        return $this->actingAs($this->owner)->getJson("/api/v1/events?since={$since}")->assertOk()->json('data');
    }
}

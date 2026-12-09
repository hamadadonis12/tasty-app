<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Security\ProgressiveDelay;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** PR #53 review, finding 1: a slot is claimed, not just checked. */
final class ProgressiveDelayTest extends TestCase
{
    private function delay(): ProgressiveDelay
    {
        return new ProgressiveDelay('test-key', free: 2, windowSeconds: 3600, baseSeconds: 10, maxSeconds: 60);
    }

    #[Test]
    public function the_free_allowance_goes_through(): void
    {
        $this->assertSame(0, $this->delay()->attempt());
        $this->assertSame(0, $this->delay()->attempt());
    }

    #[Test]
    public function past_it_two_attempts_at_the_same_moment_do_not_both_get_the_slot(): void
    {
        $this->delay()->attempt();
        $this->delay()->attempt();

        // As two parallel requests would: neither has finished its work yet.
        $first = $this->delay()->attempt();
        $second = $this->delay()->attempt();

        $this->assertSame(0, $first);
        $this->assertGreaterThan(0, $second);
    }

    #[Test]
    public function the_wait_doubles_and_stops_at_the_maximum(): void
    {
        $this->delay()->attempt();
        $this->delay()->attempt();
        $waits = [];

        foreach (range(1, 6) as $_) {
            $this->travel(61)->seconds();
            $this->assertSame(0, $this->delay()->attempt());
            $waits[] = $this->delay()->attempt();
        }

        $this->assertSame(60, max($waits));
        $this->assertLessThanOrEqual(60, min($waits));
    }

    #[Test]
    public function a_count_restarted_between_add_and_increment_still_ends_with_its_window(): void
    {
        // PR #60 review: add() saw a count that expired before increment(),
        // which restarted it with no expiry - the wait never reset again.
        Cache::extend('expires-mid-call', fn () => Cache::repository(new class extends ArrayStore
        {
            private bool $raced = false;

            public function get($key)
            {
                if (! $this->raced && str_ends_with((string) $key, ':count')) {
                    // add() looks first: the count is still there for it,
                    // and gone by the time increment() runs.
                    $this->raced = true;

                    return 1;
                }

                return parent::get($key);
            }
        }));
        config(['cache.stores.expires-mid-call' => ['driver' => 'expires-mid-call']]);
        Cache::setDefaultDriver('expires-mid-call');

        foreach (range(1, 4) as $_) {
            $this->delay()->attempt();
        }

        // A new window: the free allowance again, both at the same moment.
        $this->travel(3601)->seconds();
        $this->assertSame([0, 0], [$this->delay()->attempt(), $this->delay()->attempt()]);
    }
}

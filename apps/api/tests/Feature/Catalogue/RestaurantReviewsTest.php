<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Customers\ReviewerShortNames;
use App\Application\Ratings\OrderRatings;
use App\Domain\Orders\OrderStatus;
use App\Domain\Restaurants\RestaurantStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderRating;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * The restaurant page's Reviews tab (HungerStation plan R6): the average,
 * the count and the newest comments, each signed "Amani K." with its date,
 * and nothing a moderator hid.
 */
final class RestaurantReviewsTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'UTC'));
        $this->buildShop();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function reviews(?string $restaurant = null): TestResponse
    {
        return $this->getJson('/api/v1/customer/restaurants/'.($restaurant ?? $this->restaurant->public_id).'/ratings');
    }

    /** A published rating of a delivered order, written $minutesAgo. */
    private function rating(Customer $customer, int $score, ?string $comment, int $minutesAgo = 10): OrderRating
    {
        $order = Order::factory()->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'customer_address_id' => $this->address->id,
            'status' => OrderStatus::Delivered,
        ]);

        $rating = OrderRating::factory()->create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'restaurant_id' => $this->restaurant->id,
            'branch_id' => $this->branch->id,
            'restaurant_score' => $score,
            'comment' => $comment,
            'status' => 'published',
            'created_at' => now()->subMinutes($minutesAgo),
        ]);
        app(OrderRatings::class)->refresh((int) $this->restaurant->id, null);

        return $rating;
    }

    #[Test]
    public function the_average_the_count_and_the_twenty_newest_comments(): void
    {
        $amani = Customer::factory()->create(['first_name' => 'amani', 'last_name' => 'Kabongo', 'name' => 'Amani Kabongo', 'phone' => '+243810000002']);

        foreach (range(1, 22) as $i) {
            $this->rating($amani, $i % 2 === 0 ? 5 : 4, "Comment {$i}", minutesAgo: 100 - $i);
        }
        // Rated without a word: counts, but there is nothing to show.
        $this->rating($amani, 3, null, minutesAgo: 1);
        $this->rating($amani, 3, '', minutesAgo: 1);

        $response = $this->reviews()->assertOk()
            ->assertJsonPath('data.count', 24)
            ->assertJsonPath('data.average', 4.4)
            ->assertJsonCount(20, 'data.comments')
            ->assertJsonPath('data.comments.0', [
                'author' => 'Amani K.',
                'score' => 5,
                'comment' => 'Comment 22',
                'created_at' => now()->subMinutes(78)->toIso8601String(),
            ])
            ->assertJsonPath('data.comments.19.comment', 'Comment 3');

        // The same figures as the restaurant row.
        $this->getJson('/api/v1/customer/restaurants?lat='.self::HOME[0].'&lng='.self::HOME[1])
            ->assertJsonPath('data.restaurants.0.rating', ['average' => 4.4, 'count' => 24]);

        // Never the full name, the phone or an id.
        $body = (string) $response->getContent();
        foreach (['Kabongo', '+243810000002', '0000002', (string) $amani->public_id] as $private) {
            $this->assertStringNotContainsString($private, $body);
        }
        foreach (OrderRating::all() as $rating) {
            $this->assertStringNotContainsString((string) $rating->public_id, $body);
            $this->assertStringNotContainsString((string) $rating->order->public_id, $body);
        }
        $this->assertSame(['author', 'score', 'comment', 'created_at'], array_keys($response->json('data.comments.0')));
    }

    #[Test]
    public function a_rating_hidden_by_a_moderator_neither_counts_nor_shows(): void
    {
        $this->rating($this->customer, 5, 'Hot and fast');
        $bad = $this->rating($this->customer, 1, 'call me on +243 81 000 0000');

        app(OrderRatings::class)->moderate($bad, 'hidden', 'personal_information', User::factory()->admin()->create());

        $this->reviews()->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.average', 5)
            ->assertJsonCount(1, 'data.comments')
            ->assertJsonPath('data.comments.0.comment', 'Hot and fast');
    }

    #[Test]
    public function a_customer_with_no_usable_first_name_is_shown_without_one(): void
    {
        // Deleted accounts lose their names (AccountDeletion).
        $deleted = Customer::factory()->create(['name' => 'Deleted customer', 'first_name' => null, 'last_name' => null, 'phone' => null]);
        $this->rating($deleted, 4, 'Good rice');

        $this->reviews()->assertOk()
            ->assertJsonPath('data.comments.0.author', null)
            ->assertJsonPath('data.comments.0.comment', 'Good rice');
    }

    #[Test]
    public function a_short_name_is_one_first_name_and_one_initial(): void
    {
        $this->assertSame('Jean K.', ReviewerShortNames::shortName('jean  pierre', 'kalala'));
        $this->assertSame('Jean-Paul M.', ReviewerShortNames::shortName('Jean-Paul', 'Mbuyi Ilunga'));
        $this->assertSame('Élodie É.', ReviewerShortNames::shortName('élodie', 'émile'));
        $this->assertSame('Amani', ReviewerShortNames::shortName('Amani', ''));
        $this->assertSame('Amani', ReviewerShortNames::shortName('Amani', '2nd'));
        $this->assertNull(ReviewerShortNames::shortName('', 'Kalala'));
        $this->assertNull(ReviewerShortNames::shortName('+243810000000', ''));
        $this->assertNull(ReviewerShortNames::shortName('0810000000', 'Kalala'));
        $this->assertNull(ReviewerShortNames::shortName('amani@example.cd', ''));
        $this->assertSame(24, mb_strlen((string) ReviewerShortNames::shortName(str_repeat('a', 80), '')));
    }

    #[Test]
    public function no_ratings_is_no_average_and_no_comments(): void
    {
        $this->reviews()->assertOk()
            ->assertJsonPath('data', ['average' => null, 'count' => 0, 'comments' => []]);
    }

    #[Test]
    public function only_a_restaurant_customers_can_see_has_reviews_to_read(): void
    {
        $this->reviews((string) Str::uuid())->assertNotFound();
        $this->reviews('not-a-uuid')->assertNotFound();

        $this->restaurant->forceFill(['status' => RestaurantStatus::Suspended])->save();
        $this->reviews()->assertNotFound();
    }
}

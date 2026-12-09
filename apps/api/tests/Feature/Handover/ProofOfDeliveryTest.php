<?php

declare(strict_types=1);

namespace Tests\Feature\Handover;

use App\Application\Deliveries\DeliveryProofs;
use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Handover\HandoverService;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Accounts\Role;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Infrastructure\Payments\WebhookSignature;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\City;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\HandoverAttempt;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Proof of delivery photos (missing feature #41).
 *
 * The driver photographs the hand-over; the photo is cleaned of its metadata,
 * encrypted on the private documents disk and shown only through links that
 * expire within minutes. It can be required per city or everywhere, and is
 * always required to leave an order at the door - which only a paid order
 * may be, and which the customer then sees the photo of.
 */
final class ProofOfDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private Branch $branch;

    private MenuItem $burger;

    private Customer $customer;

    private CustomerAddress $address;

    private Driver $driver;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Storage::fake('documents');
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        config(['dispatch.auto_dispatch' => false]);

        $restaurant = Restaurant::factory()->create();
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')->create(['branch_id' => $this->branch->id]);
        }
        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create(['menu_category_id' => $category->id, 'price_centimes' => 850000]);

        $login = User::factory()->withRole(Role::Customer)->create();
        $this->customer = Customer::factory()->create(['phone' => '+243850000001', 'user_id' => $login->id]);
        $this->address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $this->customer->id]);
        $this->owner = User::factory()->owner()->create();
        $this->driver = Driver::factory()->readyInGombe()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function customerUser(): User
    {
        return User::query()->findOrFail($this->customer->user_id);
    }

    private function driverUser(): User
    {
        return User::query()->findOrFail($this->driver->user_id);
    }

    /** @param  array<string, mixed>  $extra */
    private function place(array $extra = []): TestResponse
    {
        $this->forgetAuthenticatedUser();
        $quote = $this->actingAs($this->customerUser())->postJson('/api/v1/customer/cart/validate', [
            'branch_id' => $this->branch->public_id,
            'address_id' => $this->address->public_id,
            'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
        ])->assertOk()->json('data');

        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->customerUser())
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/customer/orders', [
                'branch_id' => $this->branch->public_id,
                'address_id' => $this->address->public_id,
                'lines' => [['item_id' => $this->burger->public_id, 'quantity' => 1]],
                'quote_id' => $quote['quote']['id'],
                'client_total_centimes' => $quote['total_centimes'],
            ] + $extra);
    }

    private function paidOrderLeftAtTheDoor(): Order
    {
        $this->place(['payment_method' => 'mpesa', 'leave_at_door' => true])->assertCreated()->assertJsonPath('data.leave_at_door', true);
        $order = Order::query()->sole();

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/customer/orders/{$order->public_id}/payments", ['phone' => '0810001234'])->assertCreated();
        $payment = Payment::query()->sole();
        $body = (string) json_encode(['event_id' => (string) Str::uuid(), 'reference' => $payment->provider_reference, 'outcome' => 'succeeded',
            'amount_centimes' => $payment->amount_centimes, 'currency' => $payment->currency]);
        $this->call('POST', '/api/v1/payments/webhooks/simulated', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_TASTYLIFE_SIGNATURE' => WebhookSignature::sign($body, (string) config('payments.simulated.webhook_secret')),
        ], $body)->assertOk();

        return $order->fresh();
    }

    private function atTheDoor(Order $order, DeliveryStage $until = DeliveryStage::Arrived): Delivery
    {
        foreach ([OrderStatus::Accepted, OrderStatus::Preparing, OrderStatus::Ready] as $to) {
            app(OrderStateMachine::class)->transition($order->fresh(), $to, $this->owner);
        }

        $delivery = app(DispatchService::class)->dispatch($order->fresh());
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $this->driver);
        foreach ([DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp, DeliveryStage::ToCustomer, DeliveryStage::Arrived] as $stage) {
            $delivery = app(DeliveryStateMachine::class)->advance($delivery, $stage, $this->driver);
            if ($stage === $until) {
                break;
            }
        }

        return $delivery;
    }

    /** A JPEG carrying an EXIF block with a GPS position, as phones write it. */
    private function photoWithLocation(): UploadedFile
    {
        $image = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();

        $exif = "Exif\0\0".'MM'."\0*GPSLatitude -4.316712 GPSLongitude 15.300045";
        $segment = "\xFF\xE1".pack('n', strlen($exif) + 2).$exif;
        $path = tempnam(sys_get_temp_dir(), 'proof').'.jpg';
        file_put_contents($path, substr($jpeg, 0, 2).$segment.substr($jpeg, 2));

        return new UploadedFile($path, 'door.jpg', 'image/jpeg', null, true);
    }

    private function upload(Delivery $delivery, ?UploadedFile $photo = null): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->driverUser())
            ->post("/api/v1/driver/delivery/{$delivery->public_id}/proof-photo", ['photo' => $photo ?? $this->photoWithLocation()], ['Accept' => 'application/json']);
    }

    private function code(Delivery $delivery, string $code): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($this->driverUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/driver/delivery/{$delivery->public_id}/handover", ['code' => $code]);
    }

    #[Test]
    public function the_photo_is_kept_private_encrypted_and_without_its_location(): void
    {
        $this->place()->assertCreated();
        $delivery = $this->atTheDoor(Order::query()->sole());

        $this->upload($delivery)->assertCreated()
            ->assertJsonPath('data.proof.photo_taken', true)
            ->assertJsonPath('data.proof.photo_required', false);

        $path = (string) $delivery->fresh()->proof_photo_path;
        $stored = Storage::disk('documents')->get($path);
        $this->assertStringNotContainsString('GPSLatitude', (string) $stored);

        $plain = Crypt::decryptString((string) $stored);
        $this->assertSame("\xFF\xD8", substr($plain, 0, 2));
        $this->assertStringNotContainsString('GPSLatitude', $plain);
        $this->assertStringNotContainsString('Exif', $plain);

        // A second photo replaces the first, and the first file is gone.
        $this->upload($delivery)->assertCreated();
        $this->assertFalse(Storage::disk('documents')->exists($path));
        $this->assertCount(1, Storage::disk('documents')->allFiles());
    }

    #[Test]
    public function a_photo_is_only_taken_at_the_hand_over_and_only_of_an_image(): void
    {
        $this->place()->assertCreated();
        $delivery = $this->atTheDoor(Order::query()->sole(), DeliveryStage::AtRestaurant);

        $this->upload($delivery)->assertStatus(409)->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');
        $this->upload($delivery, UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))->assertStatus(422);
        $this->assertNull($delivery->fresh()->proof_photo_path);
    }

    #[Test]
    public function a_city_that_requires_a_photo_refuses_the_code_until_there_is_one_without_spending_an_attempt(): void
    {
        $this->place()->assertCreated();
        $delivery = $this->atTheDoor(Order::query()->sole());
        City::query()->whereKey($this->branch->city_id)->update(['proof_photo_required' => true]);
        $code = app(HandoverService::class)->issue($delivery);

        $this->code($delivery, $code)->assertStatus(409)->assertJsonPath('error.code', 'PROOF_PHOTO_REQUIRED');
        $this->assertSame(0, HandoverAttempt::query()->count());

        $this->upload($delivery)->assertCreated()->assertJsonPath('data.proof.photo_required', true);
        $this->code($delivery, $code)->assertOk()->assertJsonPath('data.delivery.stage', 'delivered');
    }

    #[Test]
    public function the_platform_setting_applies_where_the_city_does_not_decide(): void
    {
        config(['handover.proof_photo.required' => true]);
        $this->place()->assertCreated();
        $delivery = $this->atTheDoor(Order::query()->sole());

        $this->assertTrue(app(DeliveryProofs::class)->isRequired($delivery));

        City::query()->whereKey($this->branch->city_id)->update(['proof_photo_required' => false]);
        $this->assertFalse(app(DeliveryProofs::class)->isRequired($delivery->fresh()));
    }

    #[Test]
    public function only_an_order_paid_online_can_be_left_at_the_door(): void
    {
        $this->place(['leave_at_door' => true])->assertStatus(422)
            ->assertJsonValidationErrors(['leave_at_door'], 'error.details');
        $this->assertSame(0, Order::query()->count());
    }

    #[Test]
    public function leaving_an_order_at_the_door_needs_a_photo_and_the_customer_sees_it(): void
    {
        $order = $this->paidOrderLeftAtTheDoor();
        $delivery = $this->atTheDoor($order);

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->driverUser())->getJson('/api/v1/driver/delivery/current')->assertOk()
            ->assertJsonPath('data.delivery.proof.can_leave_at_door', true)
            ->assertJsonPath('data.delivery.order.cash_to_collect_centimes', 0);

        $leave = fn (): TestResponse => $this->actingAs($this->driverUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/driver/delivery/{$delivery->public_id}/left-at-door");

        $this->forgetAuthenticatedUser();
        $leave()->assertStatus(409)->assertJsonPath('error.code', 'PROOF_PHOTO_REQUIRED');

        $this->upload($delivery)->assertCreated();
        $this->forgetAuthenticatedUser();
        $leave()->assertOk()->assertJsonPath('data.delivery.stage', 'delivered');

        $delivery = $delivery->fresh();
        $this->assertTrue($delivery->left_at_door);
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $this->assertTrue(AuditLog::query()->where('action', 'delivery.left_at_door')->exists());

        $this->forgetAuthenticatedUser();
        $proof = $this->actingAs($this->customerUser())->getJson("/api/v1/customer/orders/{$order->public_id}")->assertOk()
            ->json('data.proof_of_delivery');
        $this->assertTrue($proof['left_at_door']);

        // The link works, without a sign-in, until it expires.
        $this->forgetAuthenticatedUser();
        $image = $this->get($proof['photo_url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', (string) $image->headers->get('Cache-Control'));

        $this->get($proof['photo_url'].'x')->assertForbidden();
        Carbon::setTestNow(now()->addMinutes(6));
        $this->get($proof['photo_url'])->assertForbidden();
    }

    #[Test]
    public function a_cash_order_cannot_be_left_at_the_door(): void
    {
        $this->place()->assertCreated();
        $order = Order::query()->sole();
        $order->forceFill(['leave_at_door' => true])->save();
        $delivery = $this->atTheDoor($order);
        $this->upload($delivery)->assertCreated();

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->driverUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/driver/delivery/{$delivery->public_id}/left-at-door")->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');
        $this->assertSame(DeliveryStage::Arrived, $delivery->fresh()->stage);
    }

    #[Test]
    public function a_customer_handed_the_order_does_not_see_the_photo_but_operations_do(): void
    {
        $this->place()->assertCreated();
        $order = Order::query()->sole();
        $delivery = $this->atTheDoor($order);
        $this->upload($delivery)->assertCreated();
        app(HandoverService::class)->verify($delivery, $this->driver, app(HandoverService::class)->issue($delivery));

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->getJson("/api/v1/customer/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.proof_of_delivery', null);

        $admin = User::factory()->admin()->create();
        $this->forgetAuthenticatedUser();
        $proof = $this->actingAs($admin)->getJson("/api/v1/admin/deliveries/{$delivery->public_id}")->assertOk()->json('data.proof');
        $this->assertFalse($proof['left_at_door']);
        $this->assertTrue($proof['has_photo']);
        // No link signed for whatever host the console's server called
        // (review A1): the console fetches it through the audited route.
        $this->assertNull($proof['photo_url']);
        $this->assertFalse(AuditLog::query()->where('action', 'delivery.proof_photo_viewed')->exists());

        // The order page (and from it the dispute pages) says so too, and
        // hands out no link either (review A4).
        $this->actingAs($admin)->getJson("/api/v1/admin/orders/{$order->public_id}")->assertOk()
            ->assertJsonPath('data.deliveries.0.proof.has_photo', true)
            ->assertJsonPath('data.deliveries.0.proof.photo_url', null);

        // Opening the photo is permitted, private and on the record.
        $photo = $this->actingAs($admin)->get("/api/v1/admin/deliveries/{$delivery->public_id}/proof-photo")
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame("\xFF\xD8", substr((string) $photo->getContent(), 0, 2));
        $this->assertStringContainsString('no-store', (string) $photo->headers->get('Cache-Control'));
        $this->assertSame(1, AuditLog::query()->where('action', 'delivery.proof_photo_viewed')->count());

        // Not for a customer or a driver.
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->customerUser())->getJson("/api/v1/admin/deliveries/{$delivery->public_id}/proof-photo")->assertForbidden();
    }

    #[Test]
    public function a_photo_asked_for_over_the_internal_network_is_still_one_a_browser_can_open(): void
    {
        config(['app.url' => 'https://api.tastylife.test']);
        $order = $this->paidOrderLeftAtTheDoor();
        $delivery = $this->atTheDoor($order);
        $this->upload($delivery)->assertCreated();
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->driverUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/driver/delivery/{$delivery->public_id}/left-at-door")->assertOk();

        // A customer link is signed on its path and put on the public
        // address, whatever host the request came in on (review of PR #52).
        $this->forgetAuthenticatedUser();
        $url = (string) $this->actingAs($this->customerUser())
            ->getJson("http://web:8080/api/v1/customer/orders/{$order->public_id}")
            ->assertOk()->json('data.proof_of_delivery.photo_url');
        $this->assertStringStartsWith('https://api.tastylife.test/api/v1/files/delivery-proofs/', $url);
        $this->forgetAuthenticatedUser();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get($url.'x')->assertForbidden();

        // The console's server reaches the API as http://web:8080: it gets
        // no link at all, and fetches the photo with the operator's session
        // through the audited route, which works from any host.
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson("http://web:8080/api/v1/admin/deliveries/{$delivery->public_id}")
            ->assertOk()->assertJsonPath('data.proof.photo_url', null)->assertJsonPath('data.proof.has_photo', true);
        $this->actingAs($admin)->get("http://web:8080/api/v1/admin/deliveries/{$delivery->public_id}/proof-photo")
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(1, AuditLog::query()->where('action', 'delivery.proof_photo_viewed')->count());
    }

    #[Test]
    public function photos_are_deleted_after_the_retention_period_unless_a_dispute_is_open(): void
    {
        $this->place()->assertCreated();
        $first = Order::query()->sole();
        $delivery = $this->atTheDoor($first);
        $this->upload($delivery)->assertCreated();
        app(HandoverService::class)->verify($delivery, $this->driver, app(HandoverService::class)->issue($delivery));

        DB::table('disputes')->insert([
            'public_id' => (string) Str::uuid(), 'order_id' => $first->id, 'opened_by_party' => 'customer',
            'reason_code' => 'not_delivered', 'status' => 'open', 'currency' => 'CDF', 'created_at' => now(), 'updated_at' => now(),
        ]);

        Carbon::setTestNow(now()->addDays(91));
        $this->artisan('deliveries:prune-proof-photos')->assertSuccessful();
        $this->assertNotNull($delivery->fresh()->proof_photo_path, 'An open dispute keeps the photo.');

        DB::table('disputes')->update(['status' => 'resolved']);
        $this->artisan('deliveries:prune-proof-photos')->assertSuccessful();

        $delivery = $delivery->fresh();
        $this->assertNull($delivery->proof_photo_path);
        $this->assertNotNull($delivery->proof_photo_removed_at);
        $this->assertNotNull($delivery->proof_photo_taken_at);
        $this->assertSame([], Storage::disk('documents')->allFiles());
    }

    #[Test]
    public function a_huge_photo_is_refused_from_its_header_before_it_is_decoded(): void
    {
        $this->place()->assertCreated();
        $delivery = $this->atTheDoor(Order::query()->sole());

        // A tiny PNG whose header claims 5000 x 4000 (20 MP): refused on the
        // header alone, never decoded (review A3).
        $image = imagecreatetruecolor(10, 10);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        $png = substr($png, 0, 16).pack('NN', 5000, 4000).substr($png, 24);
        $path = tempnam(sys_get_temp_dir(), 'huge').'.png';
        file_put_contents($path, $png);

        $this->upload($delivery, new UploadedFile($path, 'huge.png', 'image/png', null, true))
            ->assertStatus(422)->assertJsonPath('error.details.photo.0', 'That photograph is too large. Use one under 16 megapixels.');
        $this->assertNull($delivery->fresh()->proof_photo_path);
    }

    #[Test]
    public function a_large_photo_is_kept_no_bigger_than_1600_pixels(): void
    {
        $this->place()->assertCreated();
        $delivery = $this->atTheDoor(Order::query()->sole());

        $image = imagecreatetruecolor(2400, 1800);
        ob_start();
        imagejpeg($image, null, 60);
        $path = tempnam(sys_get_temp_dir(), 'big').'.jpg';
        file_put_contents($path, (string) ob_get_clean());

        $this->upload($delivery, new UploadedFile($path, 'big.jpg', 'image/jpeg', null, true))->assertCreated();

        $kept = Crypt::decryptString((string) Storage::disk('documents')->get((string) $delivery->fresh()->proof_photo_path));
        $size = getimagesizefromstring($kept);
        $this->assertNotFalse($size);
        $this->assertSame([1600, 1200], [$size[0], $size[1]]);
    }

    #[Test]
    public function a_cash_order_with_an_online_attempt_still_waiting_is_not_left_at_the_door(): void
    {
        // The cash rule (review F2, B5 of the PR #52 review): a pending
        // online attempt does not make a cash order paid.
        $this->place()->assertCreated();
        $order = Order::query()->sole();
        $order->forceFill(['leave_at_door' => true])->save();
        Payment::query()->create([
            'order_id' => $order->id, 'customer_id' => $this->customer->id, 'provider' => 'simulated', 'method' => 'mpesa',
            'payer_last4' => '1234', 'amount_centimes' => $order->total_centimes, 'currency' => 'CDF', 'status' => 'processing',
        ]);
        $delivery = $this->atTheDoor($order);
        $this->upload($delivery)->assertCreated();

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->driverUser())->getJson('/api/v1/driver/delivery/current')->assertOk()
            ->assertJsonPath('data.delivery.proof.can_leave_at_door', false)
            ->assertJsonPath('data.delivery.order.cash_to_collect_centimes', (int) $order->total_centimes);

        $this->actingAs($this->driverUser())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/driver/delivery/{$delivery->public_id}/left-at-door")->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');
    }
}

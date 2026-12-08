<?php

declare(strict_types=1);

namespace Tests\Feature\Drivers;

use App\Domain\Accounts\Role;
use App\Domain\Drivers\KycStatus;
use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Applying to deliver, and sending identity papers for review.
 */
final class DriverSignupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);
        Storage::fake('documents');
    }

    private function apply(array $overrides = [])
    {
        return $this->postJson('/api/v1/driver/signup', array_merge([
            'name' => 'Patrick Mbuyi',
            'phone' => '0850000042',
            'password' => 'a-long-password-42',
            'password_confirmation' => 'a-long-password-42',
            'vehicle' => ['type' => 'moto', 'plate' => '9821 AB/05'],
        ], $overrides));
    }

    /** @return array{token: string, driver: Driver} */
    private function signedUp(): array
    {
        $begun = $this->apply()->assertStatus(202);

        $token = $this->postJson('/api/v1/driver/signup/verify', [
            'phone' => '+243850000042', 'code' => $begun->json('data.code'), 'device_name' => 'driver-app',
            'application_id' => $begun->json('data.application_id'),
        ])->assertCreated()->json('data.token');

        return ['token' => $token, 'driver' => Driver::sole()];
    }

    #[Test]
    public function nothing_is_created_until_the_phone_is_verified(): void
    {
        $this->apply()->assertStatus(202)->assertJsonPath('data.phone', fn ($p) => ! str_contains($p, '850000042'));

        $this->assertSame(0, User::count());
    }

    #[Test]
    public function a_verified_application_is_a_pending_driver_who_can_sign_in(): void
    {
        ['token' => $token, 'driver' => $driver] = $this->signedUp();

        $this->assertSame(KycStatus::Pending, $driver->kyc_status);
        $this->assertTrue($driver->user->hasRole(Role::Driver->value));
        $this->assertSame('+243850000042', $driver->user->phone);
        $this->assertSame('moto', $driver->vehicles()->sole()->type->value);
        $this->assertNotSame('a-long-password-42', $driver->user->password);

        $this->withToken($token)->getJson('/api/v1/driver/profile')->assertOk();

        // Their password works through the ordinary sign-in.
        $this->postJson('/api/v1/auth/login', [
            'identifier' => '+243850000042', 'password' => 'a-long-password-42', 'device_name' => 'driver-app',
        ])->assertOk();
    }

    #[Test]
    public function a_pending_driver_cannot_go_online(): void
    {
        ['token' => $token] = $this->signedUp();

        $this->withToken($token)->postJson('/api/v1/driver/availability', ['online' => true])
            ->assertStatus(403);
    }

    #[Test]
    public function a_wrong_code_creates_nothing(): void
    {
        $id = $this->apply()->assertStatus(202)->json('data.application_id');

        $this->postJson('/api/v1/driver/signup/verify', [
            'phone' => '+243850000042', 'code' => '000000', 'device_name' => 'driver-app', 'application_id' => $id,
        ])->assertStatus(422);

        $this->assertSame(0, User::count());
    }

    #[Test]
    public function a_customer_signup_code_cannot_finish_a_driver_application(): void
    {
        $id = $this->apply()->assertStatus(202)->json('data.application_id');
        $customerCode = $this->postJson('/api/v1/customer/auth/signup', [
            'first_name' => 'A', 'last_name' => 'B', 'email' => 'ab@example.test', 'phone' => '+243850000042',
        ])->json('data.code');

        $this->postJson('/api/v1/driver/signup/verify', [
            'phone' => '+243850000042', 'code' => $customerCode, 'device_name' => 'driver-app', 'application_id' => $id,
        ])->assertStatus(422);

        $this->assertSame(0, Driver::count());
    }

    #[Test]
    public function a_stranger_cannot_take_over_someone_elses_application(): void
    {
        // The real driver applies and receives a code on their phone.
        $real = $this->apply()->assertStatus(202);

        // Someone else starts an application for the same number with their own password.
        $this->travel(2)->minutes();
        $stranger = $this->apply([
            'name' => 'Not Patrick', 'password' => 'stranger-password-7', 'password_confirmation' => 'stranger-password-7',
        ])->assertStatus(202);
        $this->assertNotSame($real->json('data.application_id'), $stranger->json('data.application_id'));

        // The real driver finishes their own application with the latest code they received.
        $this->postJson('/api/v1/driver/signup/verify', [
            'phone' => '+243850000042', 'code' => $stranger->json('data.code'), 'device_name' => 'driver-app',
            'application_id' => $real->json('data.application_id'),
        ])->assertCreated();

        $user = User::sole();
        $this->assertSame('Patrick Mbuyi', $user->name);

        // The stranger's password does not open the account.
        $this->postJson('/api/v1/auth/login', [
            'identifier' => '+243850000042', 'password' => 'stranger-password-7', 'device_name' => 'x',
        ])->assertStatus(401);
    }

    #[Test]
    public function a_code_without_the_matching_application_id_is_refused(): void
    {
        $code = $this->apply()->assertStatus(202)->json('data.code');

        $this->postJson('/api/v1/driver/signup/verify', [
            'phone' => '+243850000042', 'code' => $code, 'device_name' => 'driver-app',
            'application_id' => str_repeat('x', 40),
        ])->assertStatus(422);

        $this->assertSame(0, User::count());
    }

    #[Test]
    public function a_number_that_already_has_an_account_is_sent_to_sign_in_after_the_code(): void
    {
        User::factory()->driver()->create(['phone' => '+243850000042']);

        // Applying looks the same as for a new number (audit NF-003)...
        $started = $this->apply()->assertStatus(202);

        // ...and only the phone's holder learns the account exists.
        $this->postJson('/api/v1/driver/signup/verify', [
            'phone' => '+243850000042', 'code' => $started->json('data.code'), 'device_name' => 'driver-app',
            'application_id' => $started->json('data.application_id'),
        ])->assertStatus(422)->assertJsonPath('error.details.hint', 'use_login');
    }

    #[Test]
    public function an_unverified_driver_email_does_not_block_inviting_its_real_holder(): void
    {
        // Review L6: the email typed when applying became the sign-in
        // address, so anyone could claim an owner's address first.
        Mail::fake();
        $begun = $this->apply(['email' => 'CFO@Some-Restaurant.test'])->assertStatus(202);
        $this->postJson('/api/v1/driver/signup/verify', [
            'phone' => '+243850000042', 'code' => $begun->json('data.code'), 'device_name' => 'driver-app',
            'application_id' => $begun->json('data.application_id'),
        ])->assertCreated();

        $driver = Driver::sole();
        $this->assertSame('cfo@some-restaurant.test', $driver->contact_email);
        $this->assertStringEndsWith('@drivers.tastylife.invalid', $driver->user->email);

        $this->actingAs(User::factory()->admin()->create())->postJson('/api/v1/admin/owners', [
            'name' => 'The real CFO',
            'email' => 'cfo@some-restaurant.test',
            'restaurant_id' => Restaurant::factory()->create()->public_id,
        ])->assertCreated();
    }

    #[Test]
    public function applying_does_not_reveal_whether_an_email_has_an_account(): void
    {
        User::factory()->create(['email' => 'boss@tastylife.test']);

        $taken = $this->apply(['email' => 'boss@tastylife.test'])->assertStatus(202);
        $this->travel(2)->minutes();
        $free = $this->apply(['phone' => '+243850000043', 'email' => 'nobody@tastylife.test'])->assertStatus(202);

        $this->assertSame(array_keys($free->json('data')), array_keys($taken->json('data')));
    }

    #[Test]
    public function documents_go_to_private_storage_under_a_random_name(): void
    {
        ['token' => $token, 'driver' => $driver] = $this->signedUp();

        $this->withToken($token)->post('/api/v1/driver/documents', [
            'type' => 'id_card',
            'file' => UploadedFile::fake()->image('Patrick Mbuyi passport 12345.jpg'),
        ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonMissingPath('data.file_path');

        $document = DriverDocument::sole();
        $this->assertStringStartsWith("drivers/{$driver->public_id}/", $document->file_path);
        $this->assertStringNotContainsString('passport', $document->file_path);
        Storage::disk('documents')->assertExists($document->file_path);

        // Encrypted at rest: the stored bytes are not the JPEG.
        $this->assertStringNotContainsString("\xFF\xD8\xFF", Storage::disk('documents')->get($document->file_path));
    }

    #[Test]
    public function only_photos_and_pdfs_are_accepted(): void
    {
        ['token' => $token] = $this->signedUp();

        $this->withToken($token)->post('/api/v1/driver/documents', [
            'type' => 'licence',
            'file' => UploadedFile::fake()->create('licence.html', 10, 'text/html'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $this->assertSame(0, DriverDocument::count());
    }

    #[Test]
    public function a_new_photo_supersedes_the_one_still_waiting(): void
    {
        ['token' => $token] = $this->signedUp();

        foreach (['first.jpg', 'second.jpg'] as $name) {
            $this->withToken($token)->post('/api/v1/driver/documents', [
                'type' => 'licence', 'file' => UploadedFile::fake()->image($name),
            ], ['Accept' => 'application/json'])->assertCreated();
        }

        $this->assertSame(['superseded', 'pending'], DriverDocument::orderBy('id')->pluck('status')->all());
        $this->withToken($token)->getJson('/api/v1/driver/documents')->assertJsonCount(1, 'data');

        // Audit NF-039: the replaced file is deleted, the new one kept.
        [$old, $new] = DriverDocument::orderBy('id')->pluck('file_path')->all();
        Storage::disk('documents')->assertMissing($old);
        Storage::disk('documents')->assertExists($new);
    }

    #[Test]
    public function uploads_are_capped_per_day(): void
    {
        // Audit NF-039.
        ['token' => $token, 'driver' => $driver] = $this->signedUp();

        foreach (range(1, 20) as $n) {
            DriverDocument::create([
                'driver_id' => $driver->id, 'type' => 'photo', 'file_path' => "x/{$n}", 'status' => 'superseded',
            ]);
        }

        $this->withToken($token)->post('/api/v1/driver/documents', [
            'type' => 'photo', 'file' => UploadedFile::fake()->image('me.jpg'),
        ], ['Accept' => 'application/json'])->assertStatus(429);

        $this->travel(1)->days();

        $this->withToken($token)->post('/api/v1/driver/documents', [
            'type' => 'photo', 'file' => UploadedFile::fake()->image('me.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();
    }

    #[Test]
    public function an_approved_driver_changes_papers_through_support(): void
    {
        ['token' => $token, 'driver' => $driver] = $this->signedUp();
        $driver->forceFill(['kyc_status' => KycStatus::Approved])->save();

        $this->withToken($token)->post('/api/v1/driver/documents', [
            'type' => 'photo', 'file' => UploadedFile::fake()->image('me.jpg'),
        ], ['Accept' => 'application/json'])->assertForbidden();
    }

    #[Test]
    public function a_reviewer_can_open_a_document_and_the_opening_is_audited(): void
    {
        ['token' => $token, 'driver' => $driver] = $this->signedUp();
        $this->withToken($token)->post('/api/v1/driver/documents', [
            'type' => 'id_card', 'file' => UploadedFile::fake()->image('card.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $document = DriverDocument::sole();
        $this->app['auth']->forgetGuards();

        $url = "/api/v1/admin/drivers/{$driver->public_id}/documents/{$document->public_id}";

        $dispatcher = User::factory()->create();
        $dispatcher->givePermissionTo('admin.driver.view');
        $this->actingAs($dispatcher)->get($url, ['Accept' => 'application/json'])->assertForbidden();

        $reviewer = User::factory()->admin()->create();
        $response = $this->actingAs($reviewer)->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cache-Control', 'no-store, private');

        // Decrypted for the reviewer: a real JPEG comes back.
        $this->assertStringStartsWith("\xFF\xD8\xFF", $response->getContent());

        $this->assertSame(1, AuditLog::where('action', 'driver.document_viewed')->where('actor_id', $reviewer->id)->count());
    }
}

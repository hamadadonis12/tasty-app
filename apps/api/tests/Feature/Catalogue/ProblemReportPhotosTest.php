<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\DisputePhoto;
use App\Models\SupportCase;
use App\Models\SupportSlaTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * A problem report with photos, a case reference and the time support
 * answers by (HungerStation plan S2).
 *
 * Photos are kept the way proof-of-delivery photos are: re-encoded without
 * their metadata, encrypted on the private disk, and shown to the customer
 * only through links that stop working within minutes; staff open them
 * through the console, each view on the record.
 */
final class ProblemReportPhotosTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Storage::fake('documents');
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
        $this->me = $this->customerUser();
        config(['app.url' => 'https://api.tastylife.test']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A JPEG carrying an EXIF block with a GPS position, as phones write it. */
    private function photo(string $name = 'drink.jpg'): UploadedFile
    {
        $image = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();

        $exif = "Exif\0\0".'MM'."\0*GPSLatitude -4.316712 GPSLongitude 15.300045";
        $segment = "\xFF\xE1".pack('n', strlen($exif) + 2).$exif;
        $path = tempnam(sys_get_temp_dir(), 'report').'.jpg';
        file_put_contents($path, substr($jpeg, 0, 2).$segment.substr($jpeg, 2));

        return new UploadedFile($path, $name, 'image/jpeg', null, true);
    }

    /** @return array<string, mixed> the report, as the customer is answered */
    private function report(?User $user = null): array
    {
        $user ??= $this->me;
        $order = $this->deliveredOrder(customer: Customer::query()->where('user_id', $user->id)->sole());

        return $this->actingAs($user)->postJson("/api/v1/customer/orders/{$order->public_id}/disputes", [
            'reason_code' => 'missing_items', 'description' => '1 × Fanta',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data');
    }

    private function upload(string $dispute, ?UploadedFile $photo = null, ?User $user = null): TestResponse
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($user ?? $this->me)->post("/api/v1/customer/disputes/{$dispute}/photos",
            ['photo' => $photo ?? $this->photo()], ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()]);
    }

    #[Test]
    public function the_report_says_its_case_reference_and_when_support_answers(): void
    {
        SupportSlaTarget::query()->updateOrCreate(['priority' => 'normal'], ['response_minutes' => 45, 'resolution_minutes' => 1440]);

        $report = $this->report();

        $case = SupportCase::where('source', 'dispute')->sole();
        $this->assertMatchesRegularExpression('/^SC-[A-Z0-9]{8}$/', $report['case_reference']);
        $this->assertSame($case->reference, $report['case_reference']);
        // The response target for its priority, from the support settings.
        $this->assertSame(now()->addMinutes(45)->toIso8601String(), $report['reply_by']);
        $this->assertSame([], $report['photos']);

        // The list says the same.
        $this->actingAs($this->me)->getJson('/api/v1/customer/disputes')->assertOk()
            ->assertJsonPath('data.0.case_reference', $case->reference)
            ->assertJsonPath('data.0.reply_by', now()->addMinutes(45)->toIso8601String());

        // Once support has answered, no promise is left to keep.
        $this->actingAs($this->admin)->postJson("/api/v1/admin/disputes/{$report['id']}/status", ['status' => 'investigating'],
            ['Idempotency-Key' => 'i-1'])->assertOk();
        $this->actingAs($this->me)->getJson('/api/v1/customer/disputes')->assertOk()
            ->assertJsonPath('data.0.reply_by', null)
            ->assertJsonPath('data.0.case_reference', $case->reference);
    }

    #[Test]
    public function a_photo_is_kept_private_encrypted_and_without_its_location(): void
    {
        $report = $this->report();

        $answer = $this->upload($report['id'])->assertCreated()->json('data');

        $this->assertCount(1, $answer['photos']);
        $photo = DisputePhoto::query()->sole();
        $stored = (string) Storage::disk('documents')->get((string) $photo->path);
        $this->assertStringNotContainsString('GPSLatitude', $stored);
        $plain = Crypt::decryptString($stored);
        $this->assertSame("\xFF\xD8", substr($plain, 0, 2));
        $this->assertStringNotContainsString('GPSLatitude', $plain);
        $this->assertStringNotContainsString('Exif', $plain);
        $this->assertSame(strlen($plain), $photo->size_bytes);

        // On the public address, for a few minutes.
        $url = (string) $answer['photos'][0]['url'];
        $this->assertStringStartsWith('https://api.tastylife.test/api/v1/files/dispute-photos/', $url);
        $this->assertSame(now()->addMinutes(5)->toIso8601String(), $answer['photos'][0]['expires_at']);

        $this->forgetAuthenticatedUser();
        $path = (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $image = $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame($plain, $image->getContent());
        $this->assertStringContainsString('no-store', (string) $image->headers->get('Cache-Control'));
        $this->get($path.'x')->assertForbidden();
        $this->travel(6)->minutes();
        $this->get($path)->assertForbidden();
    }

    #[Test]
    public function only_images_only_a_few_and_only_on_ones_own_open_report(): void
    {
        $report = $this->report();

        $this->upload($report['id'], UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'))->assertStatus(422);
        // Looks like a JPEG by its name and type, is not one.
        $fake = tempnam(sys_get_temp_dir(), 'fake').'.jpg';
        file_put_contents($fake, 'not a picture at all');
        $this->upload($report['id'], new UploadedFile($fake, 'x.jpg', 'image/jpeg', null, true))->assertStatus(422);
        // Too big.
        config(['support.dispute_photos.max_kilobytes' => 256]);
        $this->upload($report['id'], UploadedFile::fake()->image('big.jpg')->size(300))->assertStatus(422);
        config(['support.dispute_photos.max_kilobytes' => 8192]);

        // Three at most.
        foreach (range(1, 3) as $n) {
            $this->upload($report['id'])->assertCreated()->assertJsonCount($n, 'data.photos');
        }
        $this->upload($report['id'])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->assertSame(3, DisputePhoto::query()->count());
        $this->assertCount(3, Storage::disk('documents')->allFiles());

        // Someone else's report is not there for them.
        $stranger = $this->customerUser(Customer::factory()->create(['phone' => '+243850000099']));
        $this->upload($report['id'], user: $stranger)->assertNotFound();

        // A closed report takes no more.
        $second = $this->report($stranger);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/disputes/{$second['id']}/status", [
            'status' => 'rejected', 'note' => 'Delivered as ordered',
        ], ['Idempotency-Key' => 'r-1'])->assertOk();
        $this->upload($second['id'], user: $stranger)->assertStatus(409)->assertJsonPath('error.code', 'DISPUTE_NOT_ALLOWED');
        $this->assertCount(3, Storage::disk('documents')->allFiles());
    }

    #[Test]
    public function staff_see_the_case_and_open_each_photo_on_the_record(): void
    {
        $report = $this->report();
        $this->upload($report['id'])->assertCreated();
        $photo = DisputePhoto::query()->sole();

        $shown = $this->actingAs($this->admin)->getJson("/api/v1/admin/disputes/{$report['id']}")->assertOk()->json('data');
        $this->assertSame($report['case_reference'], $shown['case']['reference']);
        $this->assertNotNull($shown['case']['respond_by']);
        $this->assertSame($photo->public_id, $shown['photos'][0]['id']);
        // No link for the console: it fetches through its own route.
        $this->assertArrayNotHasKey('url', $shown['photos'][0]);

        $image = $this->actingAs($this->admin)->get("/api/v1/admin/disputes/{$report['id']}/photos/{$photo->public_id}")->assertOk();
        $this->assertSame("\xFF\xD8", substr((string) $image->getContent(), 0, 2));
        $this->assertSame(1, AuditLog::query()->where('action', 'dispute.photo_viewed')->count());

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->me)->getJson("/api/v1/admin/disputes/{$report['id']}/photos/{$photo->public_id}")->assertForbidden();
        $this->actingAs($this->admin)->get("/api/v1/admin/disputes/{$report['id']}/photos/".Str::uuid())->assertNotFound();
    }

    #[Test]
    public function photos_are_deleted_a_while_after_the_report_is_closed_never_while_open(): void
    {
        $open = $this->report();
        $this->upload($open['id'])->assertCreated();

        $stranger = $this->customerUser(Customer::factory()->create(['phone' => '+243850000098']));
        $closed = $this->report($stranger);
        $this->upload($closed['id'], user: $stranger)->assertCreated();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/disputes/{$closed['id']}/status", ['status' => 'rejected', 'note' => 'Delivered as ordered'],
            ['Idempotency-Key' => 'r-2'])->assertOk();

        $this->travel(91)->days();
        $this->artisan('disputes:prune-photos')->assertSuccessful();

        $kept = DisputePhoto::query()->whereHas('dispute', fn ($q) => $q->where('public_id', $open['id']))->sole();
        $gone = DisputePhoto::query()->whereHas('dispute', fn ($q) => $q->where('public_id', $closed['id']))->sole();
        $this->assertNotNull($kept->path);
        $this->assertTrue(Storage::disk('documents')->exists((string) $kept->path));
        $this->assertNull($gone->path);
        $this->assertNotNull($gone->removed_at);
        $this->assertCount(1, Storage::disk('documents')->allFiles());

        // The customer is told it was removed rather than shown a dead link.
        $this->forgetAuthenticatedUser();
        $this->actingAs($stranger)->getJson('/api/v1/customer/disputes')->assertOk()
            ->assertJsonPath('data.0.photos.0.url', null)
            ->assertJsonPath('data.0.photos.0.removed', true);
    }
}

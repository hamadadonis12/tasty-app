<?php

declare(strict_types=1);

namespace Tests\Feature\Drivers;

use App\Application\Drivers\DriverAvailability;
use App\Application\Drivers\OnlineSessions;
use App\Application\Settlements\DriverPayoutCalendar;
use App\Models\City;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\SettlementStatement;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The driver's own figures in the driver app (enterprise gaps B2): online
 * time, acceptance rate, profile photo and next payout.
 */
final class DriverFiguresTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        // Wednesday 10 December, 10:00 in Kinshasa (UTC+1).
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function driver(): Driver
    {
        return Driver::factory()->approved()->readyInGombe()->create()->fresh();
    }

    // --- Online time ----------------------------------------------------------

    #[Test]
    public function going_online_and_offline_records_the_time_online(): void
    {
        $driver = Driver::factory()->approved()->create();
        $now = now();
        Carbon::setTestNow($now->copy()->subHours(2));
        $this->actingAs($driver->user)->postJson('/api/v1/driver/availability', ['online' => true])->assertOk();
        // A second "go online" keeps the stretch already open.
        $this->actingAs($driver->user)->postJson('/api/v1/driver/availability', ['online' => true])->assertOk();
        Carbon::setTestNow($now->copy()->subMinutes(30));
        $this->actingAs($driver->user)->postJson('/api/v1/driver/availability', ['online' => false])->assertOk();
        Carbon::setTestNow($now);

        $this->assertSame(1, DB::table('driver_online_sessions')->where('driver_id', $driver->id)->count());
        $row = DB::table('driver_online_sessions')->where('driver_id', $driver->id)->first();
        $this->assertSame(OnlineSessions::WENT_OFFLINE, $row->end_reason);

        // 90 minutes, this morning in Kinshasa.
        $this->actingAs($driver->user)->getJson('/api/v1/driver/earnings?period=today')
            ->assertOk()
            ->assertJsonPath('data.online_seconds', 5400);
    }

    #[Test]
    public function the_open_stretch_counts_up_to_now_and_only_inside_the_period(): void
    {
        $driver = $this->driver();
        $sessions = app(OnlineSessions::class);
        // Yesterday evening 22:00 to 23:00 Kinshasa: not today.
        DB::table('driver_online_sessions')->insert([
            'driver_id' => $driver->id, 'started_at' => '2026-12-09 21:00:00+00', 'ended_at' => '2026-12-09 22:00:00+00',
            'end_reason' => 'went_offline', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // From 23:30 last night, still open: 30 minutes before midnight, ten
        // hours and a half after (Kinshasa midnight is 23:00 UTC).
        $sessions->open($driver->id, CarbonImmutable::parse('2026-12-09 22:30:00', 'UTC'));

        $todayStart = CarbonImmutable::parse('2026-12-09 23:00:00', 'UTC');
        $this->assertSame(10 * 3600, $sessions->secondsBetween($driver->id, $todayStart));
    }

    #[Test]
    public function a_silent_app_closes_the_stretch_at_its_last_position(): void
    {
        $driver = $this->driver();
        app(OnlineSessions::class)->open($driver->id, now()->subHour());
        $driver->currentLocation->forceFill(['recorded_at' => now()->subMinutes(20)])->save();
        $driver->forceFill(['last_online_at' => now()->subHour()])->save();

        Artisan::call('drivers:offline-when-silent');

        $row = DB::table('driver_online_sessions')->where('driver_id', $driver->id)->first();
        $this->assertNotNull($row->ended_at);
        $this->assertSame(OnlineSessions::SILENT, $row->end_reason);
        // Online from an hour ago until the last position, 20 minutes ago.
        $this->assertSame(40 * 60, (int) CarbonImmutable::parse($row->started_at)->diffInSeconds(CarbonImmutable::parse($row->ended_at)));
    }

    #[Test]
    public function being_taken_off_the_road_closes_the_stretch(): void
    {
        $driver = $this->driver();
        app(OnlineSessions::class)->open($driver->id, now()->subMinutes(10));

        app(DriverAvailability::class)->takeOffline($driver);

        $this->assertSame(OnlineSessions::TAKEN_OFFLINE, DB::table('driver_online_sessions')->where('driver_id', $driver->id)->value('end_reason'));
        $this->assertSame(600, app(OnlineSessions::class)->secondsBetween($driver->id, now()->subHour()));
    }

    // --- Acceptance rate ------------------------------------------------------

    #[Test]
    public function acceptance_rate_counts_answers_and_misses_over_seven_days_not_orders_taken_by_others(): void
    {
        $driver = $this->driver();
        $offer = fn (string $status, int $daysAgo) => DispatchOffer::factory()->create([
            'driver_id' => $driver->id, 'status' => $status, 'offered_at' => now()->subDays($daysAgo),
        ]);
        $offer('accepted', 1);
        $offer('accepted', 2);
        $offer('accepted', 3);
        $offer('declined', 1);
        $offer('expired', 2);
        $offer('superseded', 1);   // another driver took it: not counted
        $offer('offered', 0);      // still ringing: not counted
        $offer('declined', 9);     // too old

        $this->actingAs($driver->user)->getJson('/api/v1/driver/earnings')
            ->assertOk()
            ->assertJsonPath('data.acceptance_rate', 60)
            ->assertJsonPath('data.acceptance_rate_days', 7)
            ->assertJsonPath('data.acceptance_offers', 5);
    }

    #[Test]
    public function with_no_offers_there_is_no_acceptance_rate(): void
    {
        $driver = $this->driver();

        $this->actingAs($driver->user)->getJson('/api/v1/driver/earnings')
            ->assertOk()
            ->assertJsonPath('data.acceptance_rate', null)
            ->assertJsonPath('data.online_seconds', 0);
    }

    // --- Photo ----------------------------------------------------------------

    private function photo(Driver $driver, string $status): DriverDocument
    {
        $image = imagecreatetruecolor(800, 600);
        ob_start();
        imagejpeg($image);
        $bytes = (string) ob_get_clean();
        $path = "drivers/{$driver->public_id}/".Str::uuid().'.jpg.enc';
        Storage::disk('documents')->put($path, Crypt::encryptString($bytes));

        return DriverDocument::create([
            'driver_id' => $driver->id, 'type' => 'photo', 'file_path' => $path, 'status' => $status,
            'reviewed_at' => $status === 'approved' ? now() : null,
        ]);
    }

    #[Test]
    public function the_profile_carries_a_signed_link_to_the_approved_photo_only(): void
    {
        Storage::fake('documents');
        $driver = $this->driver();
        $this->photo($driver, 'pending');

        $this->actingAs($driver->user)->getJson('/api/v1/driver/profile')
            ->assertOk()->assertJsonPath('data.photo_url', null);

        $approved = $this->photo($driver, 'approved');
        $url = $this->actingAs($driver->user)->getJson('/api/v1/driver/profile')->assertOk()->json('data.photo_url');

        $this->assertIsString($url);
        $this->assertStringContainsString("/files/driver-photos/{$approved->public_id}", $url);
        $this->assertStringContainsString('signature=', $url);

        $path = (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $response = $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $size = getimagesizefromstring((string) $response->getContent());
        $this->assertSame(400, $size[0]);

        // Without the signature, or once replaced, nothing.
        $this->get("/api/v1/files/driver-photos/{$approved->public_id}")->assertForbidden();
        $approved->forceFill(['status' => 'superseded'])->save();
        $this->get($path)->assertNotFound();
    }

    // --- Next payout ----------------------------------------------------------

    #[Test]
    public function next_payout_is_the_next_weekly_statement_and_any_statement_still_unpaid(): void
    {
        $driver = $this->driver();
        $city = City::where('is_default', true)->firstOrFail();
        SettlementStatement::create([
            'public_id' => (string) Str::uuid(), 'number' => 'DRV-2026-0001', 'party_type' => 'driver',
            'driver_id' => $driver->id, 'city_id' => $city->id, 'currency' => 'CDF',
            'period_start' => '2026-11-30 23:00:00+00', 'period_end' => '2026-12-07 23:00:00+00',
            'gross_minor' => 4_500_000, 'net_minor' => 4_500_000, 'status' => 'issued',
        ]);

        $this->actingAs($driver->user)->getJson('/api/v1/driver/earnings')
            ->assertOk()
            ->assertJsonPath('data.next_payout.schedule', 'weekly')
            // Monday 14 December, 03:00 in Kinshasa.
            ->assertJsonPath('data.next_payout.next_statement_at', '2026-12-14T02:00:00+00:00')
            ->assertJsonPath('data.next_payout.covers_from', '2026-12-07T00:00:00+01:00')
            ->assertJsonPath('data.next_payout.covers_to', '2026-12-14T00:00:00+01:00')
            ->assertJsonPath('data.next_payout.paid_within_days', null)
            ->assertJsonPath('data.next_payout.waiting.number', 'DRV-2026-0001')
            ->assertJsonPath('data.next_payout.waiting.net_minor', 4_500_000);
    }

    #[Test]
    public function on_the_statement_morning_the_next_one_is_a_week_later(): void
    {
        $this->assertSame('2026-12-14T02:00:00+00:00', DriverPayoutCalendar::nextStatementAt(CarbonImmutable::parse('2026-12-14 01:59:00', 'UTC'))->toIso8601String());
        $this->assertSame('2026-12-21T02:00:00+00:00', DriverPayoutCalendar::nextStatementAt(CarbonImmutable::parse('2026-12-14 02:00:00', 'UTC'))->toIso8601String());
    }
}

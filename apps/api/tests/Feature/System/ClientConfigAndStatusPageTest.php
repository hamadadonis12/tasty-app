<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Remote settings for the apps and the public status page (enterprise gaps
 * A8): GET /system/config with force and soft updates and maintenance mode,
 * the console page that edits it, Alertmanager's webhook, and incident notes.
 */
final class ClientConfigAndStatusPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Storage::fake('public');
        $this->admin = User::factory()->admin()->create();
    }

    private function alert(string $name, string $status = 'firing', string $severity = 'sev1', array $labels = []): array
    {
        return [
            'status' => $status,
            'labels' => ['alertname' => $name, 'severity' => $severity] + $labels,
            'annotations' => ['summary' => "{$name} is happening"],
            'startsAt' => '2026-12-12T09:00:00Z',
            'endsAt' => $status === 'resolved' ? '2026-12-12T09:30:00Z' : '0001-01-01T00:00:00Z',
            'fingerprint' => substr(md5($name.json_encode($labels)), 0, 16),
        ];
    }

    #[Test]
    public function the_apps_get_flags_versions_maintenance_and_support_without_signing_in(): void
    {
        $this->getJson('/api/v1/system/config?app=customer&platform=android&version=1.0.0')
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=60, public')
            ->assertJsonPath('data.update.status', 'none')
            ->assertJsonPath('data.maintenance.active', false)
            ->assertJsonPath('data.maintenance.message.fr', 'TastyLife est en cours de mise à jour. Veuillez réessayer dans quelques minutes.')
            ->assertJsonStructure(['data' => ['flags' => ['in-app-calls'], 'versions' => ['customer' => ['android', 'ios'], 'driver'], 'support']]);

        // Unknown flags never leave the server, and bad questions are refused.
        $this->getJson('/api/v1/system/config')->assertOk()->assertJsonMissingPath('data.flags.grouped-deliveries');
        $this->getJson('/api/v1/system/config?app=customer&platform=windows&version=1.0.0')->assertUnprocessable();
    }

    #[Test]
    public function an_admin_orders_and_hides_the_home_rows_and_the_app_gets_them(): void
    {
        $this->assertSame(
            ['banners', 'recent_searches', 'your_usual', 'offers', 'points', 'cuisines', 'picked_for_you', 'order_again'],
            $this->getJson('/api/v1/system/config')->assertOk()->json('data.home.rows'),
        );

        $rows = [
            ['key' => 'order_again', 'on' => true],
            ['key' => 'banners', 'on' => true],
            ['key' => 'cuisines', 'on' => true],
            ['key' => 'picked_for_you', 'on' => false],
            ['key' => 'offers', 'on' => true],
            ['key' => 'points', 'on' => true],
            ['key' => 'your_usual', 'on' => true],
            ['key' => 'recent_searches', 'on' => false],
        ];
        $this->actingAs($this->admin)->putJson('/api/v1/admin/app-settings', ['home_rows' => $rows])
            ->assertOk()
            ->assertJsonPath('data.settings.home_rows.0', ['key' => 'order_again', 'on' => true])
            ->assertJsonPath('data.settings.home_rows.3', ['key' => 'picked_for_you', 'on' => false]);

        $this->assertSame(
            ['order_again', 'banners', 'cuisines', 'offers', 'points', 'your_usual'],
            $this->getJson('/api/v1/system/config')->assertOk()->json('data.home.rows'),
        );

        // A row twice, an unknown row or a missing one is refused.
        $twice = $rows;
        $twice[1] = ['key' => 'order_again', 'on' => true];
        $this->actingAs($this->admin)->putJson('/api/v1/admin/app-settings', ['home_rows' => $twice])->assertUnprocessable();
        $this->actingAs($this->admin)->putJson('/api/v1/admin/app-settings', ['home_rows' => array_slice($rows, 0, 7)])->assertUnprocessable();
    }

    #[Test]
    public function an_admin_sets_a_forced_update_on_one_platform_and_maintenance_for_one_app(): void
    {
        $this->actingAs($this->admin)->putJson('/api/v1/admin/app-settings', [
            'versions' => ['customer' => ['android' => ['minimum' => '1.2.0', 'latest' => '1.3.0', 'force' => true],
                'ios' => ['minimum' => '1.2.0', 'latest' => '1.3.0', 'force' => false]]],
            'maintenance' => ['driver' => true, 'message_en' => 'Back soon.', 'message_fr' => 'De retour bientôt.'],
            'flags' => ['in-app-calls', 'grouped-deliveries'],
        ])->assertOk()->assertJsonPath('data.settings.versions.customer.android.minimum', '1.2.0');

        $config = fn (string $query) => $this->getJson("/api/v1/system/config?{$query}")->assertOk();

        $config('app=customer&platform=android&version=1.1.9')->assertJsonPath('data.update.status', 'force')
            ->assertJsonPath('data.maintenance.active', false);
        // Below the minimum on iPhone, but not forced there: a prompt only.
        $config('app=customer&platform=ios&version=1.1.9')->assertJsonPath('data.update.status', 'soft');
        $config('app=customer&platform=android&version=1.2.5')->assertJsonPath('data.update.status', 'soft');
        $config('app=customer&platform=android&version=1.3.0')->assertJsonPath('data.update.status', 'none');
        $config('app=driver&platform=android&version=1.0.0')->assertJsonPath('data.maintenance.active', true)
            ->assertJsonPath('data.maintenance.message.en', 'Back soon.');

        $flags = $config('app=customer')->json('data.flags');
        $this->assertSame(['in-app-calls', 'grouped-deliveries'], array_keys($flags));

        // Narrowing the list replaces it.
        $this->actingAs($this->admin)->putJson('/api/v1/admin/app-settings', ['flags' => ['push-notifications']])->assertOk();
        $this->assertSame(['push-notifications'], array_keys($config('app=customer')->json('data.flags')));

        $this->assertSame(2, AuditLog::query()->where('action', 'settings.client_config.changed')->count());
    }

    #[Test]
    public function settings_that_make_no_sense_are_refused_and_only_admins_may_change_them(): void
    {
        $this->actingAs($this->admin)->putJson('/api/v1/admin/app-settings', [
            'versions' => ['driver' => ['ios' => ['minimum' => '2.0.0', 'latest' => '1.9.0']]],
        ])->assertUnprocessable();
        $this->actingAs($this->admin)->putJson('/api/v1/admin/app-settings', ['flags' => ['no-such-flag']])->assertUnprocessable();
        $this->actingAs($this->admin)->putJson('/api/v1/admin/app-settings', [
            'versions' => ['driver' => ['ios' => ['minimum' => 'one']]],
        ])->assertUnprocessable();

        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->getJson('/api/v1/admin/app-settings')->assertForbidden();
        $this->actingAs($owner)->getJson('/api/v1/admin/status-page')->assertForbidden();
    }

    #[Test]
    public function alerts_mark_public_components_and_internal_ones_stay_private(): void
    {
        config(['status_page.webhook_token' => 'secret-token']);

        $this->postJson('/api/v1/admin/status-alerts', ['alerts' => []])->assertUnauthorized();
        $this->withToken('wrong')->postJson('/api/v1/admin/status-alerts', ['alerts' => []])->assertUnauthorized();

        $this->withToken('secret-token')->postJson('/api/v1/admin/status-alerts', ['version' => '4', 'alerts' => [
            $this->alert('PaymentFailures', severity: 'sev2'),
            $this->alert('DiskAlmostFull'),
            $this->alert('Anything', severity: 'sev3', labels: ['component' => 'notifications']),
        ]])->assertOk()->assertJsonPath('data.recorded', 2);

        $status = $this->getJson('/api/v1/system/status')->assertOk()->json('data');
        $states = array_column($status['components'], 'state', 'key');
        $this->assertSame(['api' => 'operational', 'ordering' => 'operational', 'payments' => 'partial_outage', 'notifications' => 'degraded'], $states);
        $this->assertSame('partial_outage', $status['overall']);
        $this->assertStringNotContainsString('DiskAlmostFull', json_encode($status));
        $this->assertStringNotContainsString('PaymentFailures', json_encode($status), 'Alert names are internal.');

        // A copy is kept for when the API cannot answer.
        $snapshot = json_decode((string) Storage::disk('public')->get('status/status.json'), true);
        $this->assertTrue($snapshot['snapshot']);
        $this->assertSame('partial_outage', $snapshot['overall']);

        $this->withToken('secret-token')->postJson('/api/v1/admin/status-alerts', ['alerts' => [
            $this->alert('PaymentFailures', 'resolved', 'sev2'),
        ]])->assertOk();
        $this->assertSame('operational', array_column($this->getJson('/api/v1/system/status')->json('data.components'), 'state', 'key')['payments']);
    }

    #[Test]
    public function without_a_token_the_webhook_does_not_exist(): void
    {
        config(['status_page.webhook_token' => '']);
        $this->withToken('anything')->postJson('/api/v1/admin/status-alerts', ['alerts' => []])->assertNotFound();
    }

    #[Test]
    public function admins_write_incident_notes_in_both_languages_and_override_a_component(): void
    {
        $id = $this->actingAs($this->admin)->postJson('/api/v1/admin/status-page/incidents', [
            'title_en' => 'Mobile money payments delayed',
            'title_fr' => 'Paiements mobile money retardés',
            'impact' => 'minor',
            'status' => 'investigating',
            'components' => ['payments'],
            'body_en' => 'Some payments take longer to confirm.',
            'body_fr' => 'Certains paiements mettent plus de temps à être confirmés.',
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->admin)->postJson("/api/v1/admin/status-page/incidents/{$id}/updates", [
            'status' => 'resolved', 'body_en' => 'Fixed.', 'body_fr' => 'Corrigé.',
        ])->assertCreated();

        $this->actingAs($this->admin)->putJson('/api/v1/admin/status-page/components/ordering', [
            'state' => 'maintenance', 'note' => 'Planned work',
        ])->assertOk()->assertJsonPath('data.overrides.ordering.state', 'maintenance');
        $this->actingAs($this->admin)->putJson('/api/v1/admin/status-page/components/nope', ['state' => null])->assertNotFound();

        $status = $this->getJson('/api/v1/system/status')->assertOk()->json('data');
        $this->assertSame('resolved', $status['incidents'][0]['status']);
        $this->assertSame('Paiements mobile money retardés', $status['incidents'][0]['title']['fr']);
        $this->assertSame(['Fixed.', 'Some payments take longer to confirm.'], array_column(array_column($status['incidents'][0]['updates'], 'body'), 'en'));
        $this->assertSame('maintenance', array_column($status['components'], 'state', 'key')['ordering']);

        $this->assertSame(1, AuditLog::query()->where('action', 'status.incident_opened')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'status.incident_updated')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'settings.status_page.changed')->count());
    }
}

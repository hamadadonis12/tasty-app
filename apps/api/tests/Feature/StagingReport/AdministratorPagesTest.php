<?php

declare(strict_types=1);

namespace Tests\Feature\StagingReport;

use App\Domain\Accounts\AdminRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging report, finding 3: an administrator was refused on pages that
 * still showed in their menu. The menu now follows the permissions the API
 * checks (admin portal, test/admin-menu.test.ts); here, which role opens
 * which of the five pages.
 *
 * - Status page: Super admin and Operations dispatcher, who run operations
 *   live and must be able to tell customers about an outage.
 * - Team, App settings, Network access, Delivery zones: Super admin only.
 *   They change who may do what, what every app does, who may reach the
 *   console, and where the whole city is delivered - like Cities.
 */
final class AdministratorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    #[Test]
    public function the_operations_dispatcher_opens_the_status_page_and_can_post_an_incident(): void
    {
        $dispatcher = User::factory()->adminWith(AdminRole::OperationsDispatcher)->create();

        $this->actingAs($dispatcher)->getJson('/api/v1/admin/status-page')->assertOk();
        $this->actingAs($dispatcher)->postJson('/api/v1/admin/status-page/incidents', [
            'title_en' => 'Orders are slow', 'title_fr' => 'Les commandes sont lentes',
            'impact' => 'minor', 'status' => 'investigating', 'components' => ['ordering'],
            'body_en' => 'We are looking into it.', 'body_fr' => 'Nous regardons.',
        ], ['Idempotency-Key' => 'incident-1'])->assertCreated();

        $this->actingAs(User::factory()->adminWith(AdminRole::Marketing)->create())
            ->getJson('/api/v1/admin/status-page')->assertForbidden();
    }

    #[Test]
    public function super_admin_only_pages_stay_closed_to_every_other_ready_made_role(): void
    {
        $pages = ['/api/v1/admin/team', '/api/v1/admin/app-settings', '/api/v1/admin/network', '/api/v1/admin/zones'];

        foreach (AdminRole::cases() as $role) {
            $admin = User::factory()->adminWith($role)->create();
            foreach ($pages as $page) {
                $this->actingAs($admin)->getJson($page)
                    ->assertStatus($role === AdminRole::SuperAdmin ? 200 : 403);
            }
        }
    }

    #[Test]
    public function what_me_reports_matches_what_the_pages_check(): void
    {
        $dispatcher = User::factory()->adminWith(AdminRole::OperationsDispatcher)->create();

        $permissions = $this->actingAs($dispatcher)->getJson('/api/v1/auth/me')->assertOk()->json('data.user.permissions');

        $this->assertContains('admin.status_page.manage', $permissions);
        $this->assertNotContains('admin.feature.manage', $permissions);
        $this->assertNotContains('admin.network.manage', $permissions);
        $this->assertNotContains('admin.city.manage', $permissions);
        $this->assertNotContains('admin.administrator.manage', $permissions);
    }
}

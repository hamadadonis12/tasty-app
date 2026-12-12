<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Customers\CatalogueCache;
use App\Models\AuditLog;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Restaurant cover photos and logos (owner request, like HungerStation):
 * uploaded by the owner or an administrator, checked, stored in several
 * sizes, audited, and sent to the customer app.
 */
final class RestaurantCoverTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Storage::fake('menu_images');
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->buildShop();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function picture(int $width, int $height, string $type = 'jpg'): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 80, 20));
        $path = tempnam(sys_get_temp_dir(), 'cover').'.'.$type;
        $type === 'png' ? imagepng($image, $path) : imagejpeg($image, $path);

        return new UploadedFile($path, "cover.{$type}", $type === 'png' ? 'image/png' : 'image/jpeg', null, true);
    }

    private function restaurants(): TestResponse
    {
        return $this->getJson('/api/v1/customer/restaurants?lat='.self::HOME[0].'&lng='.self::HOME[1])->assertOk();
    }

    #[Test]
    public function an_owner_uploads_a_cover_that_is_cut_resized_and_shown_to_customers(): void
    {
        $this->restaurants()->assertJsonPath('data.restaurants.0.cover_url', null);

        // 3000 x 1500 is wider than 16:9: the middle is kept.
        $response = $this->actingAs($this->owner)
            ->post("/api/v1/owner/restaurants/{$this->restaurant->public_id}/images/cover", ['image' => $this->picture(3000, 1500)])
            ->assertOk();

        $sizes = $response->json('data.cover_sizes');
        $this->assertSame([1200, 600], array_column($sizes, 'width'));
        $this->assertSame([675, 338], array_column($sizes, 'height'));
        $this->assertStringEndsWith('.webp', $sizes[0]['webp']);
        $this->assertStringEndsWith('.jpg', $sizes[0]['jpeg']);

        $variants = $this->restaurant->fresh()->getAttribute('cover_variants');
        $this->assertCount(4, $variants);
        foreach ($variants as $v) {
            Storage::disk('menu_images')->assertExists($v['path']);
            $this->assertStringStartsWith("restaurants/{$this->restaurant->public_id}/", $v['path']);
        }
        [$w, $h] = getimagesizefromstring(Storage::disk('menu_images')->get($variants[0]['path']));
        $this->assertSame([1200, 675], [$w, $h]);

        $this->assertSame(1, AuditLog::where('action', 'restaurant.cover_set')->count());

        // The list, the menu header and the owner's own view all carry it.
        $this->restaurants()
            ->assertJsonPath('data.restaurants.0.cover_url', $sizes[0]['jpeg'])
            ->assertJsonPath('data.restaurants.0.cover_sizes.1.width', 600);
        $this->getJson("/api/v1/customer/branches/{$this->branch->public_id}/menu?lat=".self::HOME[0].'&lng='.self::HOME[1])
            ->assertOk()->assertJsonPath('data.restaurant.cover_url', $sizes[0]['jpeg']);
        $this->actingAs($this->owner)->getJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/images")
            ->assertOk()->assertJsonPath('data.cover_url', $sizes[0]['jpeg'])->assertJsonPath('data.branches.0.cover_url', null);
    }

    #[Test]
    public function a_replaced_cover_removes_the_old_files_and_removing_it_leaves_none(): void
    {
        $url = "/api/v1/owner/restaurants/{$this->restaurant->public_id}/images/cover";
        $this->actingAs($this->owner)->post($url, ['image' => $this->picture(1600, 900)])->assertOk();
        $first = $this->restaurant->fresh()->getAttribute('cover_variants');

        $this->actingAs($this->owner)->post($url, ['image' => $this->picture(1600, 900, 'png')])->assertOk();
        foreach ($first as $v) {
            Storage::disk('menu_images')->assertMissing($v['path']);
        }
        $second = $this->restaurant->fresh()->getAttribute('cover_variants');

        $this->actingAs($this->owner)->deleteJson($url)->assertOk()->assertJsonPath('data.cover_url', null);
        foreach ($second as $v) {
            Storage::disk('menu_images')->assertMissing($v['path']);
        }
        $this->assertNull($this->restaurant->fresh()->getAttribute('cover_path'));
        $this->assertSame(1, AuditLog::where('action', 'restaurant.cover_removed')->count());
    }

    #[Test]
    public function too_small_too_long_and_not_a_picture_are_refused(): void
    {
        $url = "/api/v1/owner/restaurants/{$this->restaurant->public_id}/images/cover";

        $this->actingAs($this->owner)->post($url, ['image' => $this->picture(640, 360)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('error.details.image.0', fn ($m) => str_contains((string) $m, '800'));
        // Four times as wide as tall: too far from 16:9 to cut.
        $this->actingAs($this->owner)->post($url, ['image' => $this->picture(4000, 1000)], ['Accept' => 'application/json'])
            ->assertStatus(422);
        $this->actingAs($this->owner)->post($url, ['image' => UploadedFile::fake()->create('menu.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422);
        // Over 5 MB.
        $this->actingAs($this->owner)->post($url, ['image' => UploadedFile::fake()->image('big.jpg', 1600, 900)->size(6000)], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->assertNull($this->restaurant->fresh()->getAttribute('cover_variants'));
        $this->assertSame([], Storage::disk('menu_images')->allFiles());
    }

    #[Test]
    public function a_logo_is_square_and_a_branch_cover_wins_over_the_restaurants(): void
    {
        $this->actingAs($this->owner)
            ->post("/api/v1/owner/restaurants/{$this->restaurant->public_id}/images/logo", ['image' => $this->picture(800, 600, 'png')])
            ->assertOk()
            ->assertJsonPath('data.logo_sizes.0.width', 512)
            ->assertJsonPath('data.logo_sizes.0.height', 512)
            ->assertJsonPath('data.logo_sizes.1.width', 128);

        $this->actingAs($this->owner)->post("/api/v1/owner/restaurants/{$this->restaurant->public_id}/images/cover", ['image' => $this->picture(1600, 900)])->assertOk();
        $branchCover = $this->actingAs($this->owner)
            ->post("/api/v1/owner/branches/{$this->branch->public_id}/cover", ['image' => $this->picture(1600, 900)])
            ->assertOk()->json('data.cover_url');

        $this->assertNotNull($branchCover);
        $this->assertSame(1, AuditLog::where('action', 'branch.cover_set')->count());
        $this->restaurants()
            ->assertJsonPath('data.restaurants.0.cover_url', $branchCover)
            ->assertJsonPath('data.restaurants.0.logo_url', fn ($u) => is_string($u) && str_ends_with($u, '-512.jpg'));

        // "All branches" is read-only.
        $this->actingAs($this->owner)->post('/api/v1/owner/branches/all/cover', ['image' => $this->picture(1600, 900)], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    #[Test]
    public function a_logo_stored_before_sizes_were_kept_is_still_served(): void
    {
        // Served over https only (plan §6).
        Storage::fake('menu_images', ['url' => 'https://images.example.test']);
        $this->restaurant->forceFill(['logo_path' => 'restaurants/old/logo.png'])->save();
        app(CatalogueCache::class)->bump();

        $this->restaurants()
            ->assertJsonPath('data.restaurants.0.logo_url', 'https://images.example.test/restaurants/old/logo.png')
            ->assertJsonPath('data.restaurants.0.logo_sizes', []);
    }

    #[Test]
    public function only_people_with_menu_rights_at_this_restaurant_may_change_it(): void
    {
        $url = "/api/v1/owner/restaurants/{$this->restaurant->public_id}/images/cover";

        // Another restaurant's owner: as if it did not exist.
        $stranger = User::factory()->owner()->create();
        $this->actingAs($stranger)->post($url, ['image' => $this->picture(1600, 900)], ['Accept' => 'application/json'])->assertNotFound();

        // Kitchen staff, without menu rights.
        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $staff->id, 'role' => 'staff']);
        $this->actingAs($staff)->post($url, ['image' => $this->picture(1600, 900)], ['Accept' => 'application/json'])->assertForbidden();

        $this->assertSame([], Storage::disk('menu_images')->allFiles());
    }

    #[Test]
    public function an_administrator_sets_and_removes_covers_with_restaurant_rights_only(): void
    {
        $admin = User::factory()->admin()->create();
        $url = "/api/v1/admin/restaurants/{$this->restaurant->public_id}/images/cover";

        $this->actingAs($admin)->post($url, ['image' => $this->picture(1600, 900)])->assertOk()
            ->assertJsonPath('data.cover_sizes.0.width', 1200);
        $this->actingAs($admin)->getJson("/api/v1/admin/restaurants/{$this->restaurant->public_id}")
            ->assertOk()->assertJsonPath('data.cover_url', fn ($u) => is_string($u) && str_ends_with($u, '-1200.jpg'));
        $this->actingAs($admin)->post("/api/v1/admin/branches/{$this->branch->public_id}/cover", ['image' => $this->picture(1600, 900)])->assertOk();
        $this->actingAs($admin)->deleteJson("/api/v1/admin/branches/{$this->branch->public_id}/cover")->assertOk()->assertJsonPath('data.cover_url', null);
        $this->actingAs($admin)->deleteJson($url)->assertOk();

        $audit = AuditLog::where('action', 'restaurant.cover_set')->sole();
        $this->assertSame($admin->id, $audit->actor_id);

        // An administrator holding only the orders permission may not.
        $narrow = User::factory()->create();
        $narrow->givePermissionTo('admin.order.view');
        $this->actingAs($narrow)->post($url, ['image' => $this->picture(1600, 900)], ['Accept' => 'application/json'])->assertForbidden();
    }
}

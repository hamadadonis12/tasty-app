<?php

declare(strict_types=1);

namespace Tests\Feature\Menus;

use App\Models\Branch;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Row 24: menu photographs are stored where a redeploy cannot lose them,
 * stripped of their metadata, and replaced rather than accumulated.
 */
final class MenuImageTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Branch $branch;

    private MenuItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Storage::fake('menu_images');

        $restaurant = Restaurant::factory()->create();
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $this->owner->id]);

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->item = MenuItem::factory()->create(['menu_category_id' => $category->id]);
    }

    /**
     * A real JPEG with an EXIF block spliced in after the start-of-image
     * marker - which is where a phone camera puts the GPS position.
     */
    private function photoWithLocation(): UploadedFile
    {
        $image = imagecreatetruecolor(2400, 1200);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 120, 40));
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();

        $exif = "Exif\0\0".'GPSLatitude=-4.3167;GPSLongitude=15.3000;OwnerHomeAddress';
        $segment = "\xFF\xE1".pack('n', strlen($exif) + 2).$exif;

        $path = tempnam(sys_get_temp_dir(), 'photo').'.jpg';
        file_put_contents($path, substr($jpeg, 0, 2).$segment.substr($jpeg, 2));

        return new UploadedFile($path, 'kitchen.jpg', 'image/jpeg', null, true);
    }

    private function upload(UploadedFile $file): TestResponse
    {
        return $this->actingAs($this->owner)->post(
            "/api/v1/owner/branches/{$this->branch->public_id}/menu/items/{$this->item->public_id}/image",
            ['image' => $file],
            ['Accept' => 'application/json'],
        );
    }

    #[Test]
    public function the_stored_photo_carries_no_location_or_other_metadata(): void
    {
        $original = $this->photoWithLocation();
        $this->assertStringContainsString('GPSLatitude', (string) file_get_contents($original->getRealPath()));

        $this->upload($original)->assertOk();

        $stored = Storage::disk('menu_images')->get($this->item->fresh()->image_path);

        $this->assertStringNotContainsString('GPSLatitude', $stored);
        $this->assertStringNotContainsString('OwnerHomeAddress', $stored);
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertSame("\xFF\xD8", substr($stored, 0, 2), 'Not a JPEG.');
    }

    #[Test]
    public function a_large_photo_is_scaled_down(): void
    {
        $this->upload($this->photoWithLocation())->assertOk();

        [$width, $height] = getimagesizefromstring(Storage::disk('menu_images')->get($this->item->fresh()->image_path));

        $this->assertSame(1600, $width);
        $this->assertSame(800, $height);
    }

    #[Test]
    public function replacing_a_photo_removes_the_old_file(): void
    {
        $this->upload($this->photoWithLocation())->assertOk();
        $first = $this->item->fresh()->image_path;

        $this->upload($this->photoWithLocation())->assertOk();
        $second = $this->item->fresh()->image_path;

        $this->assertNotSame($first, $second, 'A new photo must get a new URL, or a CDN would serve the old one.');
        Storage::disk('menu_images')->assertMissing($first);
        Storage::disk('menu_images')->assertExists($second);
    }

    #[Test]
    public function the_url_comes_from_the_storage_disk(): void
    {
        $this->upload($this->photoWithLocation())
            ->assertOk()
            ->assertJsonPath('data.image_url', Storage::disk('menu_images')->url($this->item->fresh()->image_path));
    }

    #[Test]
    public function a_small_file_claiming_huge_dimensions_is_refused_before_decoding(): void
    {
        // Audit NF-010: a few bytes declaring 20000 x 20000 pixels.
        $ihdr = pack('NNCCCCC', 20000, 20000, 8, 2, 0, 0, 0);
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr));
        $path = tempnam(sys_get_temp_dir(), 'bomb').'.png';
        file_put_contents($path, $png);

        $this->upload(new UploadedFile($path, 'bomb.png', 'image/png', null, true))
            ->assertStatus(422)
            ->assertJsonPath('error.details.image.0', 'That photograph is too large. Use one under 40 megapixels.');

        $this->assertNull($this->item->fresh()->image_path);
    }

    #[Test]
    public function a_file_that_only_claims_to_be_an_image_is_refused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fake').'.jpg';
        file_put_contents($path, "\xFF\xD8\xFF\xE0<?php echo 'not a photo'; ?>");

        $this->upload(new UploadedFile($path, 'menu.jpg', 'image/jpeg', null, true))->assertStatus(422);

        $this->assertNull($this->item->fresh()->image_path);
    }
}

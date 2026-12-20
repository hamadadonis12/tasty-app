<?php

declare(strict_types=1);

namespace Tests\Feature\Demo;

use App\Console\Commands\DemoPictures;
use App\Models\MenuItem;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

final class DemoPicturesTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->buildShop();
    }

    #[Test]
    public function every_restaurant_and_dish_without_a_picture_gets_a_matching_demo_photo(): void
    {
        Http::fake(['images.unsplash.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg'])]);
        $fries = MenuItem::factory()->create(['menu_category_id' => $this->category->id, 'name' => 'Frites maison']);
        $own = MenuItem::factory()->create(['menu_category_id' => $this->category->id, 'name' => 'Own photo', 'image_path' => 'menu/own.jpg']);

        $this->artisan('demo:pictures')->assertSuccessful();

        $cover = (string) $this->restaurant->refresh()->cover_path;
        $this->assertStringStartsWith('https://images.unsplash.com/', $cover);
        $this->assertStringContainsString(DemoPictures::MARK, $cover);

        $burger = (string) $this->dish->refresh()->image_path;
        $this->assertTrue(collect(DemoPictures::PHOTOS['burger'])->contains(fn (string $id): bool => str_contains($burger, $id)), 'A burger gets a burger photo.');
        $this->assertStringContainsString(DemoPictures::PHOTOS['fries'][0], (string) $fries->refresh()->image_path);
        $this->assertSame('menu/own.jpg', $own->refresh()->image_path, 'A restaurant\'s own photo is never replaced.');

        // The customer menu sends the link as it is.
        $this->getJson('/api/v1/customer/branches/'.$this->branch->public_id.'/menu?lat='.self::HOME[0].'&lng='.self::HOME[1])
            ->assertOk()
            ->assertSee('images.unsplash.com', false);
    }

    #[Test]
    public function a_link_that_does_not_answer_is_not_used_and_remove_takes_only_the_demo_pictures_away(): void
    {
        Http::fake([
            'images.unsplash.com/'.DemoPictures::PHOTOS['burger'][0].'*' => Http::response('', 404),
            'images.unsplash.com/*' => Http::response('', 200, ['Content-Type' => 'image/jpeg']),
        ]);
        $own = MenuItem::factory()->create(['menu_category_id' => $this->category->id, 'name' => 'Own', 'image_path' => 'menu/own.jpg']);

        $this->artisan('demo:pictures')->assertSuccessful();
        $this->assertStringNotContainsString(DemoPictures::PHOTOS['burger'][0], (string) $this->dish->refresh()->image_path);
        $this->assertNotNull($this->dish->image_path);

        $this->artisan('demo:pictures --remove')->assertSuccessful();
        $this->assertNull($this->dish->refresh()->image_path);
        $this->assertNull(Restaurant::query()->find($this->restaurant->id)?->cover_path);
        $this->assertSame('menu/own.jpg', $own->refresh()->image_path);
    }

    #[Test]
    public function it_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('demo:pictures')->assertFailed();
        $this->assertNull($this->dish->refresh()->image_path);
    }
}

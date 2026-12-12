<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Http\Api\V1\Resources\CustomerOrderResource;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Restaurant;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The restaurant's logo the customer app downloads for the iPhone's Live
 * Activity (close-out): small, a JPEG, or nothing.
 */
final class LiveActivityLogoTest extends TestCase
{
    private function order(array $restaurant): Order
    {
        $model = new Restaurant;
        $model->forceFill($restaurant);
        $branch = new Branch;
        $branch->setRelation('restaurant', $model);
        $order = new Order;
        $order->setRelation('branch', $branch);

        return $order;
    }

    #[Test]
    public function the_smallest_size_still_wide_enough_is_chosen(): void
    {
        $variant = fn (int $width, string $format): array => ['width' => $width, 'height' => $width, 'format' => $format, 'path' => "logos/l-{$width}.{$format}"];
        $order = $this->order(['logo_variants' => [
            $variant(512, 'jpeg'), $variant(512, 'webp'),
            $variant(256, 'jpeg'), $variant(256, 'webp'),
            $variant(128, 'webp'),
            $variant(64, 'jpeg'),
        ]]);

        $this->assertSame(Storage::disk('menu_images')->url('logos/l-256.jpeg'), CustomerOrderResource::logoUrl($order));
    }

    #[Test]
    public function an_old_single_logo_is_used_as_it_is_and_no_logo_is_null(): void
    {
        // Served over https only (plan §6).
        config(['filesystems.disks.menu_images.url' => 'https://images.example.test']);
        Storage::forgetDisk('menu_images');
        $this->assertSame(
            Storage::disk('menu_images')->url('restaurants/old/logo.png'),
            CustomerOrderResource::logoUrl($this->order(['logo_path' => 'restaurants/old/logo.png'])),
        );
        $this->assertNull(CustomerOrderResource::logoUrl($this->order([])));
        $this->assertNull(CustomerOrderResource::logoUrl(new Order));
    }
}

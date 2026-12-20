<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Customers\CatalogueCache;
use App\Models\MenuItem;
use App\Models\Restaurant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Demo pictures for a staging or local catalogue: a cover photo for every
 * restaurant that has none, and a photo for every dish that has none, so
 * the apps look like a real store while restaurants upload their own.
 *
 * The pictures are links to free food photos (Unsplash licence: free to use,
 * no permission needed), stored as the picture's link. Each link carries
 * `tl=demo`, so `--remove` takes away only these and never a restaurant's
 * own upload. Every link is checked first; one that does not answer is not
 * used. Refused in production.
 */
final class DemoPictures extends Command
{
    protected $signature = 'demo:pictures
        {--remove : Take the demo pictures away again}
        {--no-check : Do not check the links first (no internet)}';

    protected $description = 'Give restaurants and dishes without a picture a demo photo (local and staging only)';

    public const MARK = 'tl=demo';

    private const BASE = 'https://images.unsplash.com/';

    /**
     * Photo per kind of food. The first matching word in a dish's name (then
     * its category, then the restaurant) picks the photo.
     *
     * @var array<string, list<string>>
     */
    public const PHOTOS = [
        'burger' => ['photo-1568901346375-23c9450c58cd', 'photo-1550547660-d9450f859349', 'photo-1606755962773-d324e0a13086'],
        'pizza' => ['photo-1513104890138-7c749659a591', 'photo-1565299624946-b28f40a0ae38'],
        'fries' => ['photo-1573080496219-bb080dd4f877'],
        'chicken' => ['photo-1626645738196-c2a7c87a8f58', 'photo-1608039755401-742074f0548d'],
        'wings' => ['photo-1608039755401-742074f0548d'],
        'salad' => ['photo-1512621776951-a57141f2eefd'],
        'pasta' => ['photo-1621996346565-e3dbc646d9a9'],
        'sushi' => ['photo-1579871494447-9811cf80d66c'],
        'fish' => ['photo-1519708227418-c8fd9a32b7a2'],
        'grill' => ['photo-1544025162-d76694265947'],
        'rice' => ['photo-1512058564366-18510be2db19'],
        'wrap' => ['photo-1529006557810-274b9b2fc783'],
        'coffee' => ['photo-1509042239860-f550ce710b93'],
        'juice' => ['photo-1600271886742-f049cd451bba'],
        'shake' => ['photo-1572490122747-3968b75cc699'],
        'soda' => ['photo-1622483767028-3f66f32aef97'],
        'cake' => ['photo-1578985545062-69928b1d9587'],
        'ice cream' => ['photo-1563805042-7684c019e1cb'],
        'breakfast' => ['photo-1533089860892-a7c6f0a88666'],
        'pancake' => ['photo-1567620905732-2d1ec7ab7445'],
        'food' => ['photo-1504674900247-0877df9cc836', 'photo-1546069901-ba9599a7e63c'],
    ];

    /**
     * Other words, in English and French, for the same kinds.
     *
     * @var array<string, string>
     */
    private const WORDS = [
        'burger' => 'burger', 'cheese' => 'burger', 'smash' => 'burger',
        'pizza' => 'pizza', 'margherita' => 'pizza',
        'fries' => 'fries', 'frites' => 'fries', 'chips' => 'fries', 'side' => 'fries', 'accompagnement' => 'fries',
        'wing' => 'wings', 'ailes' => 'wings',
        'chicken' => 'chicken', 'poulet' => 'chicken', 'nugget' => 'chicken', 'tender' => 'chicken', 'crispy' => 'chicken',
        'salad' => 'salad', 'salade' => 'salad', 'healthy' => 'salad', 'bowl' => 'salad',
        'pasta' => 'pasta', 'pâtes' => 'pasta', 'spaghetti' => 'pasta', 'italian' => 'pasta',
        'sushi' => 'sushi', 'maki' => 'sushi', 'japanese' => 'sushi',
        'fish' => 'fish', 'poisson' => 'fish', 'tilapia' => 'fish', 'capitaine' => 'fish', 'seafood' => 'fish',
        'grill' => 'grill', 'brochette' => 'grill', 'steak' => 'grill', 'beef' => 'grill', 'boeuf' => 'grill', 'bbq' => 'grill', 'meat' => 'grill', 'viande' => 'grill', 'chèvre' => 'grill', 'goat' => 'grill',
        'rice' => 'rice', 'riz' => 'rice', 'pondu' => 'rice', 'fumbwa' => 'rice', 'congolese' => 'rice', 'local' => 'rice',
        'wrap' => 'wrap', 'shawarma' => 'wrap', 'sandwich' => 'wrap', 'kebab' => 'wrap', 'tacos' => 'wrap',
        'coffee' => 'coffee', 'café' => 'coffee', 'cafe' => 'coffee', 'latte' => 'coffee', 'cappuccino' => 'coffee', 'espresso' => 'coffee', 'tea' => 'coffee', 'thé' => 'coffee',
        'juice' => 'juice', 'jus' => 'juice', 'smoothie' => 'juice',
        'shake' => 'shake', 'milkshake' => 'shake',
        'soda' => 'soda', 'coca' => 'soda', 'cola' => 'soda', 'fanta' => 'soda', 'sprite' => 'soda', 'drink' => 'soda', 'boisson' => 'soda', 'water' => 'soda', 'eau' => 'soda', 'beer' => 'soda', 'bière' => 'soda',
        'cake' => 'cake', 'gâteau' => 'cake', 'dessert' => 'cake', 'cookie' => 'cake', 'brownie' => 'cake', 'sweet' => 'cake',
        'ice cream' => 'ice cream', 'glace' => 'ice cream', 'sundae' => 'ice cream',
        'breakfast' => 'breakfast', 'petit-déjeuner' => 'breakfast', 'omelette' => 'breakfast', 'egg' => 'breakfast', 'oeuf' => 'breakfast',
        'pancake' => 'pancake', 'crêpe' => 'pancake', 'waffle' => 'pancake', 'gaufre' => 'pancake',
    ];

    /** @var array<string, bool> */
    private array $works = [];

    public function handle(CatalogueCache $cache): int
    {
        if (app()->environment('production')) {
            $this->error('demo:pictures does not run in production: real restaurants upload their own photos.');

            return self::FAILURE;
        }

        if ($this->option('remove')) {
            $covers = Restaurant::query()->where('cover_path', 'like', '%'.self::MARK.'%')->update(['cover_path' => null, 'cover_variants' => null]);
            $dishes = MenuItem::query()->where('image_path', 'like', '%'.self::MARK.'%')->update(['image_path' => null, 'image_variants' => null]);
            $cache->bump();
            $this->info("Removed demo pictures: {$covers} restaurant covers, {$dishes} dishes.");

            return self::SUCCESS;
        }

        $covers = 0;
        $dishes = 0;
        $skipped = 0;

        Restaurant::query()->with('cuisines')->orderBy('id')->each(function (Restaurant $restaurant) use (&$covers, &$skipped): void {
            if ($this->hasPicture($restaurant->getAttribute('cover_path'), $restaurant->getAttribute('cover_variants'))) {
                return;
            }
            $words = $restaurant->name.' '.$restaurant->cuisines->pluck('name')->implode(' ');
            $url = $this->photo($words, (int) $restaurant->id, 1200, 600);
            if ($url === null) {
                $skipped++;

                return;
            }
            $restaurant->forceFill(['cover_path' => $url, 'cover_variants' => null])->save();
            $covers++;
        });

        MenuItem::query()->with(['category.restaurant.cuisines'])->orderBy('id')->each(function (MenuItem $item) use (&$dishes, &$skipped): void {
            if ($this->hasPicture($item->getAttribute('image_path'), $item->getAttribute('image_variants'))) {
                return;
            }
            $category = $item->category;
            $restaurant = $category?->restaurant;
            $url = $this->photo(
                (string) $item->getAttribute('name'),
                (int) $item->id,
                800,
                800,
                [(string) $category?->getAttribute('name'), $restaurant === null ? '' : $restaurant->name.' '.$restaurant->cuisines->pluck('name')->implode(' ')],
            );
            if ($url === null) {
                $skipped++;

                return;
            }
            $item->forceFill(['image_path' => $url, 'image_variants' => null])->save();
            $dishes++;
        });

        $cache->bump();
        $this->info("Demo pictures added: {$covers} restaurant covers, {$dishes} dishes.");
        if ($skipped > 0) {
            $this->warn("{$skipped} left without a picture: no demo photo link answered.");
        }

        return self::SUCCESS;
    }

    private function hasPicture(mixed $path, mixed $variants): bool
    {
        return (is_string($path) && trim($path) !== '') || (is_array($variants) && $variants !== []);
    }

    /**
     * The photo link for these words: the first kind found in the main
     * words, then in each fallback, then general food. Several photos of a
     * kind take turns, so a menu of burgers is not one picture repeated.
     *
     * @param  list<string>  $fallbacks
     */
    public function photo(string $words, int $seed, int $width, int $height, array $fallbacks = []): ?string
    {
        foreach ([$words, ...$fallbacks] as $text) {
            $kind = self::kindOf($text);
            if ($kind !== null && ($url = $this->pick($kind, $seed, $width, $height)) !== null) {
                return $url;
            }
        }

        return $this->pick('food', $seed, $width, $height);
    }

    public static function kindOf(string $text): ?string
    {
        $text = mb_strtolower($text);
        foreach (self::WORDS as $word => $kind) {
            if (str_contains($text, $word)) {
                return $kind;
            }
        }

        return null;
    }

    private function pick(string $kind, int $seed, int $width, int $height): ?string
    {
        $ids = self::PHOTOS[$kind];
        for ($i = 0; $i < count($ids); $i++) {
            $id = $ids[($seed + $i) % count($ids)];
            $url = self::BASE.$id."?w={$width}&h={$height}&fit=crop&auto=format&q=80&".self::MARK;
            if ($this->answers($url)) {
                return $url;
            }
        }

        return null;
    }

    private function answers(string $url): bool
    {
        if ($this->option('no-check')) {
            return true;
        }

        return $this->works[$url] ??= (function () use ($url): bool {
            try {
                $response = Http::timeout(10)->head($url);

                return $response->successful() && str_starts_with((string) $response->header('Content-Type'), 'image/');
            } catch (Throwable) {
                return false;
            }
        })();
    }
}

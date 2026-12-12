<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/**
 * A restaurant's cover photo and logo, and a branch's own cover (owner
 * request, like HungerStation).
 *
 * Set by the owner in the restaurant portal or by an administrator in the
 * console; the same rules and the same audit entry either way. A change
 * empties the cached restaurant lists and menus (CatalogueCache), so
 * customers see it on their next refresh.
 */
final class RestaurantImages
{
    public const KINDS = ['cover', 'logo'];

    public function __construct(
        private readonly ImageVariants $images,
        private readonly AuditLogger $audit,
        private readonly CatalogueCache $cache,
    ) {}

    /** @param 'cover'|'logo' $kind */
    public function set(Restaurant|Branch $model, string $kind, UploadedFile $upload, User $actor): void
    {
        $folder = $model instanceof Restaurant
            ? 'restaurants/'.$model->public_id
            : 'restaurants/'.$model->restaurant()->value('public_id').'/branches/'.$model->public_id;

        // Written before the old files are removed, so a failure leaves the
        // previous picture in place.
        $variants = $this->images->store($upload, $kind, $folder);
        $previous = $model->getAttribute("{$kind}_variants");

        $model->forceFill([
            "{$kind}_path" => $variants[0]['path'] ?? null,
            "{$kind}_variants" => $variants,
        ])->save();

        $this->images->delete(is_array($previous) ? $previous : null);

        $this->audit->record(
            $this->action($model, $kind, 'set'),
            $model,
            $actor,
            null,
            ['had_picture' => $previous !== null],
            ['sizes' => array_values(array_unique(array_map(fn (array $v): int => $v['width'], $variants)))],
        );
        $this->cache->bump();
    }

    /** @param 'cover'|'logo' $kind */
    public function remove(Restaurant|Branch $model, string $kind, User $actor): void
    {
        $previous = $model->getAttribute("{$kind}_variants");
        if ($previous === null && $model->getAttribute("{$kind}_path") === null) {
            return;
        }

        $model->forceFill(["{$kind}_path" => null, "{$kind}_variants" => null])->save();
        $this->images->delete(is_array($previous) ? $previous : null);

        $this->audit->record($this->action($model, $kind, 'removed'), $model, $actor, null, ['had_picture' => true], ['had_picture' => false]);
        $this->cache->bump();
    }

    /**
     * The pictures the apps show for a storefront. A branch's own cover wins
     * over the restaurant's.
     *
     * @return array{cover_url: ?string, cover_sizes: list<array{width: int, height: int, jpeg: ?string, webp: ?string}>, logo_url: ?string, logo_sizes: list<array{width: int, height: int, jpeg: ?string, webp: ?string}>}
     */
    public static function present(Restaurant $restaurant, ?Branch $branch = null): array
    {
        $branchCover = $branch?->getAttribute('cover_variants');
        $cover = ImageVariants::present(is_array($branchCover) && $branchCover !== [] ? $branchCover : self::variants($restaurant, 'cover'));
        $logo = ImageVariants::present(self::variants($restaurant, 'logo'));

        return [
            'cover_url' => $cover['url'],
            'cover_sizes' => $cover['sizes'],
            'logo_url' => $logo['url'],
            'logo_sizes' => $logo['sizes'],
        ];
    }

    /**
     * For the portals: the restaurant's own pictures and, separately, a
     * branch's own cover (null when it uses the restaurant's).
     *
     * @return array{cover_url: ?string, cover_sizes: list<array{width: int, height: int, jpeg: ?string, webp: ?string}>}
     */
    public static function branchOwn(Branch $branch): array
    {
        $variants = $branch->getAttribute('cover_variants');
        $cover = ImageVariants::present(is_array($variants) ? $variants : null);

        return ['cover_url' => $cover['url'], 'cover_sizes' => $cover['sizes']];
    }

    /** @return list<array{width: int, height: int, format: string, path: string}>|null */
    private static function variants(Restaurant $restaurant, string $kind): ?array
    {
        $value = $restaurant->getAttribute("{$kind}_variants");

        return is_array($value) ? $value : null;
    }

    private function action(Restaurant|Branch $model, string $kind, string $verb): string
    {
        return ($model instanceof Restaurant ? 'restaurant' : 'branch').".{$kind}_{$verb}";
    }
}

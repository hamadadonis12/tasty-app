<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Http\Api\V1\Resources\CataloguePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Cuisine;
use App\Models\HelpArticle;
use App\Models\Tag;
use App\Support\Localized;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public reference data for the customer app: cities with their support
 * contacts, the cuisines and tags to filter by, and help articles
 * (audit G-117, G-111, G-129). Nothing here is private.
 */
final class CatalogueController extends Controller
{
    public function cities(): JsonResponse
    {
        return ApiResponse::data(
            City::where('active', true)->orderByDesc('is_default')->orderBy('name')->get()
                ->map(fn (City $c): array => CataloguePresenter::city($c))->values()->all()
        );
    }

    public function filters(): JsonResponse
    {
        return ApiResponse::data([
            'cuisines' => Cuisine::where('active', true)->orderBy('position')->orderBy('id')->get()
                ->map(fn (Cuisine $c): array => CataloguePresenter::listEntry($c))->values()->all(),
            'tags' => Tag::where('active', true)->orderBy('position')->orderBy('id')->get()
                ->map(fn (Tag $t): array => CataloguePresenter::listEntry($t))->values()->all(),
        ]);
    }

    /**
     * Published help articles, in the language of the request.
     */
    public function helpArticles(Request $request): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:60']]);
        $term = trim((string) $request->query('q', ''));

        $articles = HelpArticle::where('published', true)
            ->orderBy('position')->orderBy('id')->get()
            ->map(fn (HelpArticle $a): array => [
                'id' => $a->getAttribute('public_id'),
                'slug' => $a->getAttribute('slug'),
                'category' => $a->getAttribute('category'),
                'title' => Localized::pick($a, 'title'),
                'body' => Localized::pick($a, 'body'),
                'updated_at' => $a->getAttribute('updated_at')?->toIso8601String(),
            ])
            ->filter(fn (array $a): bool => $term === ''
                || mb_stripos($a['title'], $term) !== false
                || mb_stripos($a['body'], $term) !== false)
            ->values()->all();

        return ApiResponse::data($articles);
    }
}

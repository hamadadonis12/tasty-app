<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Application\Ratings\OrderRatings;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Cuisine;
use App\Models\OrderRating;
use App\Models\Tag;
use App\Support\Localized;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Cuisines and tags (lists owners choose from) and rating moderation
 * (audit G-111).
 */
final class CatalogueController extends Controller
{
    use RequiresPermission;

    public function index(Request $request, string $list): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCatalogueManage);
        $model = $this->modelFor($list);

        return ApiResponse::data($model::query()->orderBy('position')->orderBy('id')->get()
            ->map(fn (Model $m): array => $this->entry($m, $list))->values()->all());
    }

    public function store(Request $request, string $list): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCatalogueManage);
        $model = $this->modelFor($list);
        $validated = $request->validate([
            'name_en' => ['required', 'string', 'max:80'],
            'name_fr' => ['required', 'string', 'max:80'],
            ...Localized::rules(['name' => 80]),
            'code' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9-]+$/'],
            'position' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $code = $validated['code'] ?? Str::slug($validated['name_en']);
        if ($model::query()->where('code', $code)->exists()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['code' => [__('That code is already used.')]]);
        }

        $entry = $model::query()->create([
            'code' => $code, 'name_en' => $validated['name_en'], 'name_fr' => $validated['name_fr'],
            ...Localized::values($validated, ['name']),
            // New entries go to the end of the list unless placed.
            'position' => $validated['position'] ?? ((int) $model::query()->max('position') + 1), 'active' => true,
        ]);
        app(AuditLogger::class)->record("catalogue.{$list}_created", $entry, $request->user(), null, null, ['code' => $code]);

        return ApiResponse::data($this->entry($entry, $list), status: 201);
    }

    public function update(Request $request, string $list, string $id): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCatalogueManage);
        $model = $this->modelFor($list);
        $validated = $request->validate([
            'name_en' => ['sometimes', 'string', 'max:80'],
            'name_fr' => ['sometimes', 'string', 'max:80'],
            ...Localized::rules(['name' => 80]),
            'active' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ]);

        $entry = $model::query()->where('public_id', $id)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $before = $entry->only(array_keys($validated));
        $entry->forceFill($validated)->save();
        app(AuditLogger::class)->record("catalogue.{$list}_updated", $entry, $request->user(), null, $before, $validated);
        app(CatalogueCache::class)->bump();

        return ApiResponse::data($this->entry($entry, $list));
    }

    public function ratings(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCatalogueManage);
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['published', 'hidden'])],
            'with_comment' => ['nullable', 'boolean'],
            // Reported by the restaurant as abusive (restaurant portal, "Reviews"), oldest report first.
            'reported' => ['nullable', 'boolean'],
        ]);

        $ratings = OrderRating::query()
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->when($request->boolean('with_comment'), fn ($q) => $q->whereNotNull('comment'))
            ->when($request->boolean('reported'), fn ($q) => $q->reportedAndUnhandled()->reorder()->orderBy('reported_at'))
            ->with(['order:id,public_id,reference', 'restaurant:id,name', 'driver.user:id,name', 'moderator:id,name'])
            ->orderByDesc('id')
            ->paginate(25);

        $ratings->setCollection($ratings->getCollection()->map(fn (OrderRating $r): array => [
            'id' => $r->getAttribute('public_id'),
            'order_reference' => $r->getRelationValue('order')?->getAttribute('reference'),
            'restaurant' => $r->getRelationValue('restaurant')?->getAttribute('name'),
            'driver' => $r->getRelationValue('driver')?->getRelationValue('user')?->getAttribute('name'),
            'restaurant_score' => (int) $r->getAttribute('restaurant_score'),
            'driver_score' => $r->getAttribute('driver_score'),
            'comment' => $r->getAttribute('comment'),
            'status' => $r->getAttribute('status'),
            'moderation_code' => $r->getAttribute('moderation_code'),
            'moderated_by' => $r->getRelationValue('moderator')?->getAttribute('name'),
            'reply' => $r->getAttribute('reply'),
            'reported_at' => $r->getAttribute('reported_at')?->toIso8601String(),
            'report_reason' => $r->getAttribute('report_reason'),
            'report_note' => $r->getAttribute('report_note'),
            'created_at' => $r->getAttribute('created_at')?->toIso8601String(),
        ]));

        return ApiResponse::paginated($ratings, meta: ['moderation_codes' => OrderRatings::MODERATION_CODES]);
    }

    public function moderate(Request $request, string $rating, OrderRatings $ratings): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCatalogueManage);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['published', 'hidden'])],
            'moderation_code' => ['required_if:status,hidden', 'nullable', Rule::in(OrderRatings::MODERATION_CODES)],
        ]);

        $model = OrderRating::where('public_id', $rating)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $ratings->moderate($model, $validated['status'], $validated['moderation_code'] ?? null, $request->user());

        return ApiResponse::data(['id' => $rating, 'status' => $validated['status']]);
    }

    /** @return class-string<Cuisine|Tag> */
    private function modelFor(string $list): string
    {
        return match ($list) {
            'cuisines' => Cuisine::class,
            'tags' => Tag::class,
            default => throw DomainException::of(ErrorCode::NotFound),
        };
    }

    /** @return array<string, mixed> */
    private function entry(Model $m, string $list): array
    {
        return [
            'id' => $m->getAttribute('public_id'),
            'code' => $m->getAttribute('code'),
            'name_en' => $m->getAttribute('name_en'),
            'name_fr' => $m->getAttribute('name_fr'),
            ...Localized::present($m, ['name']),
            'active' => (bool) $m->getAttribute('active'),
            'position' => (int) $m->getAttribute('position'),
            'restaurants' => (int) \DB::table($list === 'cuisines' ? 'restaurant_cuisines' : 'restaurant_tags')
                ->where($list === 'cuisines' ? 'cuisine_id' : 'tag_id', $m->getKey())->count(),
        ];
    }
}

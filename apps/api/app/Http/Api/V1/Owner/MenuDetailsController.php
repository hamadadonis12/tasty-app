<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Application\Menus\ComboSaving;
use App\Application\Menus\MenuImages;
use App\Application\Menus\MenuSchedule;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\CataloguePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\MenuAvailabilityWindow;
use App\Models\MenuCategory;
use App\Models\MenuCombo;
use App\Models\MenuItem;
use App\Models\MenuItemPhoto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Serving times, photos and combos (audit G-125).
 *
 * Restaurant-wide like the rest of the menu text: a breakfast window or a
 * combo set at one branch applies at every branch of the restaurant. Only
 * owners (menu permission) change them.
 */
final class MenuDetailsController extends Controller
{
    use ResolvesOwnerBranch;

    /** Replace a category's serving windows. An empty list means all day. */
    public function categoryWindows(Request $request, string $branch, string $category): JsonResponse
    {
        $validated = $this->validateWindows($request);
        $model = $this->menuBranch($request, $branch);

        $record = MenuCategory::where('public_id', $category)->where('restaurant_id', $model->restaurant_id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $windows = $this->replaceWindows('menu_category_id', (int) $record->getKey(), $validated['windows']);
        $this->audit('menu.category_serving_times_set', $record, $windows);

        return ApiResponse::data(['id' => $record->getAttribute('public_id'), 'serving_times' => $windows]);
    }

    /** Replace a dish's own serving windows (overriding its category's). */
    public function itemWindows(Request $request, string $branch, string $item): JsonResponse
    {
        $validated = $this->validateWindows($request);
        $model = $this->menuBranch($request, $branch);
        $record = $this->itemFor($model, $item);

        $windows = $this->replaceWindows('menu_item_id', (int) $record->getKey(), $validated['windows']);
        $this->audit('menu.item_serving_times_set', $record, $windows);

        return ApiResponse::data(['id' => $record->getAttribute('public_id'), 'own_serving_times' => $windows]);
    }

    public function addPhoto(Request $request, string $branch, string $item, MenuImages $images): JsonResponse
    {
        $request->validate(['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']]);
        $model = $this->menuBranch($request, $branch);
        $record = $this->itemFor($model, $item);

        $photo = $images->addPhoto($record, $request->file('image'));
        $this->audit('menu.item_photo_added', $record, ['photo' => $photo->getAttribute('public_id')]);
        app(CatalogueCache::class)->bump();

        return ApiResponse::data([
            'id' => $photo->getAttribute('public_id'),
            'url' => MenuImages::url((string) $photo->getAttribute('path')),
        ], status: 201);
    }

    public function deletePhoto(Request $request, string $branch, string $photo, MenuImages $images): JsonResponse
    {
        $model = $this->menuBranch($request, $branch);

        $record = MenuItemPhoto::where('public_id', $photo)
            ->whereHas('item.category', fn ($q) => $q->where('restaurant_id', $model->restaurant_id))
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $item = $record->getRelationValue('item') ?? MenuItem::find($record->getAttribute('menu_item_id'));
        $images->deletePhoto($record);
        if ($item instanceof MenuItem) {
            $this->audit('menu.item_photo_removed', $item, ['photo' => $photo]);
        }
        app(CatalogueCache::class)->bump();

        return ApiResponse::noContent();
    }

    // --- Combos ---------------------------------------------------------------

    public function combos(Request $request, string $branch): JsonResponse
    {
        $model = $this->authorizedBranchFor($request, $branch, 'view');

        return ApiResponse::data(MenuCombo::where('restaurant_id', $model->restaurant_id)
            ->with('components.item')->orderBy('position')->orderBy('id')->get()
            ->map(fn (MenuCombo $c): array => CataloguePresenter::combo($c))->values()->all());
    }

    public function storeCombo(Request $request, string $branch): JsonResponse
    {
        $validated = $this->validateCombo($request, creating: true);
        $model = $this->menuBranch($request, $branch);
        $this->checkSaving($model, $validated, null);

        $combo = DB::transaction(function () use ($model, $validated): MenuCombo {
            $combo = MenuCombo::create([
                'restaurant_id' => $model->restaurant_id,
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'price_centimes' => $validated['price_centimes'],
                'active' => $validated['active'] ?? true,
                'position' => $validated['position'] ?? 0,
            ]);
            $this->syncComponents($model, $combo, $validated['items']);

            return $combo;
        });

        $this->audit('menu.combo_created', $combo, ['name' => $combo->getAttribute('name'), 'price_centimes' => $combo->getAttribute('price_centimes')]);
        app(CatalogueCache::class)->bump();

        return ApiResponse::data(CataloguePresenter::combo($combo->load('components.item')), status: 201);
    }

    public function updateCombo(Request $request, string $branch, string $combo): JsonResponse
    {
        $validated = $this->validateCombo($request, creating: false);
        $model = $this->menuBranch($request, $branch);
        $record = $this->comboFor($model, $combo);
        $this->checkSaving($model, $validated, $record);

        DB::transaction(function () use ($model, $record, $validated): void {
            $record->forceFill(array_intersect_key($validated, array_flip(['name', 'description', 'price_centimes', 'active', 'position'])))->save();
            if (isset($validated['items'])) {
                $this->syncComponents($model, $record, $validated['items']);
            }
        });

        $this->audit('menu.combo_updated', $record, array_diff_key($validated, ['items' => true, 'confirm_no_saving' => true]));
        app(CatalogueCache::class)->bump();

        return ApiResponse::data(CataloguePresenter::combo($record->fresh(['components.item']) ?? $record));
    }

    public function destroyCombo(Request $request, string $branch, string $combo): JsonResponse
    {
        $model = $this->menuBranch($request, $branch);
        $record = $this->comboFor($model, $combo);
        $this->audit('menu.combo_deleted', $record, ['name' => $record->getAttribute('name')]);
        $record->delete();
        app(CatalogueCache::class)->bump();

        return ApiResponse::noContent();
    }

    // --- Helpers --------------------------------------------------------------

    /** @return array{windows: list<array{weekday: int, starts_at: string, ends_at: string}>} */
    private function validateWindows(Request $request): array
    {
        $validated = $request->validate([
            'windows' => ['present', 'array', 'max:28'],
            'windows.*.weekday' => ['required', 'integer', 'between:0,6'],
            'windows.*.starts_at' => ['required', 'date_format:H:i'],
            'windows.*.ends_at' => ['required', 'date_format:H:i'],
        ]);

        foreach ($validated['windows'] as $i => $w) {
            if ($w['starts_at'] >= $w['ends_at']) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    "windows.{$i}.ends_at" => [__('A serving time must end after it starts.')],
                ]);
            }
        }

        return $validated;
    }

    /**
     * @param  list<array{weekday: int, starts_at: string, ends_at: string}>  $windows
     * @return list<array{weekday: int, starts_at: string, ends_at: string}>
     */
    private function replaceWindows(string $column, int $id, array $windows): array
    {
        return DB::transaction(function () use ($column, $id, $windows): array {
            MenuAvailabilityWindow::where($column, $id)->delete();
            foreach ($windows as $w) {
                MenuAvailabilityWindow::create([
                    $column => $id,
                    'weekday' => (int) $w['weekday'],
                    'starts_at' => $w['starts_at'],
                    'ends_at' => $w['ends_at'],
                ]);
            }

            DB::afterCommit(fn () => app(CatalogueCache::class)->bump());

            return MenuSchedule::present(MenuAvailabilityWindow::where($column, $id)->orderBy('weekday')->orderBy('starts_at')->get());
        });
    }

    /** @return array<string, mixed> */
    private function validateCombo(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$required, 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'price_centimes' => [$required, 'integer', 'min:0', 'max:100000000'],
            'active' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:999'],
            'items' => [$required, 'array', 'min:2', 'max:10'],
            'items.*.item_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:20'],
            // Sell it even though it saves nothing (staging report, S4).
            'confirm_no_saving' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * A combo must cost less than its dishes bought separately, at the menu
     * price (staging report, S4), unless the owner says it is meant that way.
     *
     * @param  array<string, mixed>  $validated
     */
    private function checkSaving(Branch $branch, array $validated, ?MenuCombo $current): void
    {
        if (! empty($validated['confirm_no_saving'])) {
            return;
        }
        if (! isset($validated['price_centimes']) && ! isset($validated['items'])) {
            return;
        }

        $price = (int) ($validated['price_centimes'] ?? $current?->getAttribute('price_centimes'));

        if (isset($validated['items'])) {
            $parts = array_map(fn (array $entry): array => [$this->itemFor($branch, $entry['item_id']), (int) ($entry['quantity'] ?? 1)], $validated['items']);
            $separate = ComboSaving::separateTotal($parts);
        } else {
            $separate = $current === null ? 0 : ComboSaving::of($current->load('components.item'))['separate_price_centimes'];
        }

        if ($separate > 0 && $price >= $separate) {
            $currency = (string) ($branch->getAttribute('currency') ?? 'CDF');
            $amount = $currency === 'USD'
                ? '$'.number_format($separate / 100, 2, '.', ',')
                : number_format(intdiv($separate, 100), 0, ',', ' ').' FC';

            throw DomainException::of(ErrorCode::ValidationFailed, [
                'price_centimes' => [__('The dishes in this combo cost :amount bought separately. Set a lower price so the combo saves the customer money, or confirm that it saves nothing.', ['amount' => $amount])],
                'separate_price_centimes' => $separate,
            ]);
        }
    }

    /**
     * @param  array<int, array{item_id: string, quantity?: ?int}>  $items
     */
    private function syncComponents(Branch $branch, MenuCombo $combo, array $items): void
    {
        $combo->components()->delete();

        foreach ($items as $entry) {
            $item = $this->itemFor($branch, $entry['item_id']);
            $combo->components()->create([
                'menu_item_id' => $item->getKey(),
                'quantity' => (int) ($entry['quantity'] ?? 1),
            ]);
        }
    }

    private function comboFor(Branch $branch, string $publicId): MenuCombo
    {
        return MenuCombo::where('public_id', $publicId)->where('restaurant_id', $branch->restaurant_id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function itemFor(Branch $branch, string $publicId): MenuItem
    {
        return MenuItem::where('public_id', $publicId)
            ->whereHas('category', fn ($q) => $q->where('restaurant_id', $branch->restaurant_id))
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function menuBranch(Request $request, string $branch): Branch
    {
        $model = $this->writableBranchFor($request, $branch);

        if (! $this->user($request)->hasPermissionTo(Permission::OwnerMenuManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        return $model;
    }

    /**
     * @param  array<int|string, mixed>  $after
     */
    private function audit(string $action, Model $subject, array $after): void
    {
        app(AuditLogger::class)->record(action: $action, subject: $subject, after: $after);
    }
}

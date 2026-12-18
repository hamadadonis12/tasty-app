<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Application\Customers\CatalogueCache;
use App\Application\Menus\MenuImages;
use App\Application\Partners\WebhookUrlGuard;
use App\Application\Realtime\EventBus;
use App\Domain\Menus\Availability;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuAvailabilityWindow;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use App\Models\PosConnection;
use App\Models\PosMenuImport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * MENU PUSH (docs/integrations/pos-api.md, "Menu push"): the POS sends its
 * whole menu for a location, and TastyLife makes the branch's menu match.
 *
 * Everything is matched by the POS's own ids (`external_id`, its PLU),
 * stored on TastyLife's categories, dishes, option groups and options, so
 * sending the same menu twice changes nothing and sending a new price
 * changes only that price.
 *
 * What a push does, and does not do:
 * - Categories and dishes are created or updated (name, description, price,
 *   category, order on the menu, serving times). Dish text and prices are
 *   restaurant-wide in TastyLife: a push from one branch's POS changes them
 *   for the restaurant's other branches too. The diff says so.
 * - Whether a dish can be ordered is per branch: `available: false` makes it
 *   sold out at this branch until it is made available again; a dish the
 *   POS sent before and leaves out now is hidden at this branch. Dishes made
 *   in the portal (with no external_id) are never touched.
 * - Option groups and options of each dish are created, updated, and those
 *   the POS made and no longer sends are removed. Options cannot be sold
 *   out per branch in TastyLife yet: an option sent with `available: false`
 *   is left out of the dish.
 * - Images given by URL are fetched in the background (https, public
 *   addresses only, the same checks as webhooks), cleaned like an upload,
 *   and only when the URL changed since the last push.
 *
 * A dry run returns the same diff and changes nothing. A sandbox location
 * is always a dry run. The menu is checked whole before anything is
 * written; one error and nothing changes.
 */
final class PosMenuPush
{
    public function __construct(
        private readonly WebhookUrlGuard $urls,
        private readonly MenuImages $images,
        private readonly EventBus $events,
        private readonly PosWebhooks $webhooks,
    ) {}

    /**
     * The rules a pushed menu must follow; the controller checks them before
     * queueing, so a malformed menu is refused at once (422).
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $time = ['required', 'date_format:H:i'];
        $max = max(1, (int) config('pos.api.max_menu_items', 2000));

        return [
            'currency' => ['nullable', 'string', 'size:3'],
            'categories' => ['present', 'array', 'max:200'],
            'categories.*.external_id' => ['required', 'string', 'max:100', 'distinct'],
            'categories.*.name' => ['required', 'string', 'max:255'],
            'categories.*.position' => ['nullable', 'integer', 'min:0', 'max:65000'],
            'categories.*.schedule' => ['nullable', 'array', 'max:50'],
            'categories.*.schedule.*.weekday' => ['required', 'integer', 'between:0,6'],
            'categories.*.schedule.*.starts_at' => $time,
            'categories.*.schedule.*.ends_at' => $time,
            'option_groups' => ['nullable', 'array', 'max:500'],
            'option_groups.*.external_id' => ['required', 'string', 'max:100', 'distinct'],
            'option_groups.*.name' => ['required', 'string', 'max:255'],
            'option_groups.*.min_select' => ['nullable', 'integer', 'min:0', 'max:50'],
            'option_groups.*.max_select' => ['nullable', 'integer', 'min:1', 'max:50'],
            'option_groups.*.options' => ['required', 'array', 'min:1', 'max:100'],
            'option_groups.*.options.*.external_id' => ['required', 'string', 'max:100'],
            'option_groups.*.options.*.name' => ['required', 'string', 'max:255'],
            'option_groups.*.options.*.price_centimes' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'option_groups.*.options.*.available' => ['nullable', 'boolean'],
            'items' => ['present', 'array', 'max:'.$max],
            'items.*.external_id' => ['required', 'string', 'max:100', 'distinct'],
            'items.*.category_external_id' => ['required', 'string', 'max:100'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.price_centimes' => ['required', 'integer', 'min:0', 'max:100000000000'],
            'items.*.available' => ['nullable', 'boolean'],
            'items.*.image_url' => ['nullable', 'string', 'max:2048', 'starts_with:https://'],
            'items.*.position' => ['nullable', 'integer', 'min:0', 'max:65000'],
            'items.*.option_group_external_ids' => ['nullable', 'array', 'max:20'],
            'items.*.option_group_external_ids.*' => ['string', 'max:100'],
            'items.*.schedule' => ['nullable', 'array', 'max:50'],
            'items.*.schedule.*.weekday' => ['required', 'integer', 'between:0,6'],
            'items.*.schedule.*.starts_at' => $time,
            'items.*.schedule.*.ends_at' => $time,
        ];
    }

    /**
     * Checks that need the whole menu: references, ranges, the currency.
     *
     * @param  array<string, mixed>  $menu
     * @return array<string, list<string>> field => messages; empty when fine
     */
    public static function problems(array $menu, Branch $branch): array
    {
        $errors = [];
        $categories = array_column((array) ($menu['categories'] ?? []), null, 'external_id');
        $groups = array_column((array) ($menu['option_groups'] ?? []), null, 'external_id');

        $currency = $menu['currency'] ?? null;
        if ($currency !== null && strtoupper((string) $currency) !== strtoupper((string) ($branch->getAttribute('currency') ?? 'CDF'))) {
            $errors['currency'][] = __('The menu is in :sent but this branch sells in :branch.', ['sent' => (string) $currency, 'branch' => (string) ($branch->getAttribute('currency') ?? 'CDF')]);
        }

        foreach ((array) ($menu['option_groups'] ?? []) as $i => $group) {
            $min = (int) ($group['min_select'] ?? 0);
            $max = (int) ($group['max_select'] ?? 1);
            if ($min > $max) {
                $errors["option_groups.{$i}.min_select"][] = __('min_select cannot be more than max_select.');
            }
            $ids = array_column((array) ($group['options'] ?? []), 'external_id');
            if (count($ids) !== count(array_unique($ids))) {
                $errors["option_groups.{$i}.options"][] = __('Two options of this group have the same external_id.');
            }
        }

        foreach ((array) ($menu['items'] ?? []) as $i => $item) {
            if (! isset($categories[$item['category_external_id'] ?? ''])) {
                $errors["items.{$i}.category_external_id"][] = __('No category with this external_id in the menu.');
            }
            foreach ((array) ($item['option_group_external_ids'] ?? []) as $j => $ref) {
                if (! isset($groups[$ref])) {
                    $errors["items.{$i}.option_group_external_ids.{$j}"][] = __('No option group with this external_id in the menu.');
                }
            }
        }

        foreach (['categories', 'items'] as $kind) {
            foreach ((array) ($menu[$kind] ?? []) as $i => $row) {
                foreach ((array) ($row['schedule'] ?? []) as $j => $window) {
                    if (($window['starts_at'] ?? '') >= ($window['ends_at'] ?? '')) {
                        $errors["{$kind}.{$i}.schedule.{$j}"][] = __('A serving time must end after it starts, on the same day.');
                    }
                }
            }
        }

        return $errors;
    }

    /** Runs a queued import: checks, works out the diff, and applies it unless a dry run. */
    public function run(PosMenuImport $import): PosMenuImport
    {
        $claimed = PosMenuImport::query()->whereKey($import->id)->where('status', PosMenuImport::QUEUED)
            ->update(['status' => PosMenuImport::RUNNING, 'started_at' => now(), 'updated_at' => now()]);

        if ($claimed !== 1) {
            return $import->fresh() ?? $import;
        }

        $import->refresh();
        $connection = PosConnection::query()->findOrFail($import->pos_connection_id);
        $branch = Branch::query()->findOrFail($connection->branch_id);
        $menu = $import->payload;
        $apply = ! $import->dry_run && ! $connection->isSandbox();

        try {
            $validator = Validator::make($menu, self::rules());
            $errors = $validator->fails() ? $validator->errors()->toArray() : self::problems($menu, $branch);

            if ($errors !== []) {
                $import->forceFill(['status' => PosMenuImport::FAILED, 'errors' => $errors, 'finished_at' => now()])->save();
                $this->finished($connection, $import);

                return $import;
            }

            $plan = new MenuPlan;
            $images = [];

            $run = function () use ($connection, $branch, $menu, $apply, $plan, &$images): void {
                $images = $this->sync($connection, $branch, $menu, $apply, $plan);
            };

            $apply ? DB::transaction($run) : $run();

            if ($apply) {
                app(CatalogueCache::class)->bump();
                $this->events->restaurantAvailabilityChanged($branch);
                foreach ($images as [$itemId, $url]) {
                    $this->fetchImage($itemId, $url, $plan);
                }
            }

            $import->forceFill([
                'status' => PosMenuImport::SUCCEEDED,
                'summary' => $plan->summary() + ['applied' => $apply],
                'diff' => $plan->diff,
                'warnings' => $plan->warnings,
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            report($e);
            $import->forceFill([
                'status' => PosMenuImport::FAILED,
                'errors' => ['menu' => [__('The menu could not be applied. Nothing was changed. Try again, or contact TastyLife support with this import id.')]],
                'finished_at' => now(),
            ])->save();
        }

        $this->finished($connection, $import);

        return $import;
    }

    /**
     * Tells the POS its push is done (menu.import_finished), so it need not
     * keep asking the status address. Sent for every push, whatever events
     * the location chose: the POS asked for this one.
     */
    private function finished(PosConnection $connection, PosMenuImport $import): void
    {
        $this->webhooks->queue($connection, PosPayloads::MENU_IMPORT_FINISHED, [
            'import' => self::describe($import, false) + [
                'status_url' => url("/api/v1/pos/locations/{$connection->public_id}/menu/imports/{$import->public_id}"),
            ],
        ], 'menu-import-'.$import->public_id);
    }

    /**
     * @param  array<string, mixed>  $menu
     * @return list<array{0: int, 1: string}> images to fetch after the commit: item id, URL
     */
    private function sync(PosConnection $connection, Branch $branch, array $menu, bool $apply, MenuPlan $plan): array
    {
        $restaurantId = (int) $branch->restaurant_id;
        $plan->warnings[] = __('Dish names, descriptions and prices are shared by every branch of the restaurant: this push changes them for all of them.');

        // Categories.
        $categoryIds = [];
        $existing = MenuCategory::query()->where('restaurant_id', $restaurantId)->whereNotNull('external_id')->get()->keyBy('external_id');

        foreach (array_values((array) $menu['categories']) as $i => $row) {
            $wanted = ['name' => (string) $row['name'], 'position' => (int) ($row['position'] ?? $i)];
            $category = $existing->get($row['external_id']);

            if ($category === null) {
                $plan->add('categories', 'create', ['external_id' => $row['external_id'], 'name' => $wanted['name']]);
                $category = $apply ? MenuCategory::create(['restaurant_id' => $restaurantId, 'external_id' => $row['external_id']] + $wanted) : null;
            } else {
                $this->update($plan, 'categories', $category, $row['external_id'], $wanted, $apply);
            }

            $categoryIds[$row['external_id']] = $category?->id;

            if (array_key_exists('schedule', $row) && $row['schedule'] !== null) {
                $this->schedule($plan, 'category', $category, (string) $row['external_id'], (array) $row['schedule'], $apply);
            }
        }

        // Dishes.
        $groups = array_column((array) ($menu['option_groups'] ?? []), null, 'external_id');
        $items = MenuItem::query()
            ->whereHas('category', fn ($q) => $q->where('restaurant_id', $restaurantId))
            ->whereNotNull('external_id')
            ->with('modifierGroups.modifiers')
            ->get()->keyBy('external_id');
        $previousImages = $this->previousImageUrls($connection);
        $images = [];
        $sent = [];

        foreach (array_values((array) $menu['items']) as $i => $row) {
            $sent[] = $row['external_id'];
            $wanted = [
                'name' => (string) $row['name'],
                'description' => $row['description'] ?? null,
                'price_centimes' => (int) $row['price_centimes'],
                'position' => (int) ($row['position'] ?? $i),
            ];
            $item = $items->get($row['external_id']);
            $categoryId = $categoryIds[$row['category_external_id']] ?? null;

            if ($item === null) {
                $plan->add('items', 'create', ['external_id' => $row['external_id'], 'name' => $wanted['name'], 'price_centimes' => $wanted['price_centimes']]);
                $item = $apply ? MenuItem::create(['menu_category_id' => $categoryId, 'external_id' => $row['external_id']] + $wanted) : null;
            } else {
                $this->update($plan, 'items', $item, $row['external_id'], $wanted + ($categoryId === null ? [] : ['menu_category_id' => $categoryId]), $apply);
            }

            $this->availability($plan, $branch, $item, (string) $row['external_id'], ($row['available'] ?? true) !== false, $apply);
            $this->optionGroups($plan, $item, (string) $row['external_id'], array_map(fn (string $ref): array => $groups[$ref], (array) ($row['option_group_external_ids'] ?? [])), $apply);

            if (array_key_exists('schedule', $row) && $row['schedule'] !== null) {
                $this->schedule($plan, 'item', $item, (string) $row['external_id'], (array) $row['schedule'], $apply);
            }

            $url = $row['image_url'] ?? null;
            if (is_string($url) && $url !== '' && ($item === null || $item->image_path === null || ($previousImages[$row['external_id']] ?? null) !== $url)) {
                $plan->add('images', 'fetch', ['external_id' => $row['external_id'], 'url' => $url]);
                if ($item !== null) {
                    $images[] = [$item->id, $url];
                }
            }
        }

        // Dishes the POS sent before and not now: hidden at this branch.
        foreach ($items as $externalId => $item) {
            if (! in_array((string) $externalId, $sent, true)) {
                $this->availability($plan, $branch, $item, (string) $externalId, null, $apply);
            }
        }

        $untouched = MenuItem::query()->whereHas('category', fn ($q) => $q->where('restaurant_id', $restaurantId))->whereNull('external_id')->count();
        if ($untouched > 0) {
            $plan->warnings[] = __(':count dishes made in the portal have no POS id and were left as they are.', ['count' => $untouched]);
        }

        return $images;
    }

    /**
     * @param  array<string, mixed>  $wanted
     */
    private function update(MenuPlan $plan, string $kind, MenuCategory|MenuItem|MenuItemModifierGroup|MenuItemModifier $model, string $externalId, array $wanted, bool $apply, array $context = []): void
    {
        $changes = [];
        foreach ($wanted as $field => $value) {
            $current = $model->getAttribute($field);
            if ($current !== $value && ! (is_numeric($current) && is_numeric($value) && (int) $current === (int) $value)) {
                $changes[$field] = ['from' => $current, 'to' => $value];
            }
        }

        if ($changes === []) {
            return;
        }

        $plan->add($kind, 'update', $context + ['external_id' => $externalId, 'changes' => $changes]);

        if ($apply) {
            $model->forceFill(array_map(fn (array $c): mixed => $c['to'], $changes))->save();
        }
    }

    /** Sold out, available, or hidden ($available null: no longer on the POS menu). */
    private function availability(MenuPlan $plan, Branch $branch, ?MenuItem $item, string $externalId, ?bool $available, bool $apply): void
    {
        $target = match ($available) {
            true => Availability::Available,
            false => Availability::OutOfStockUntilOpen,
            null => Availability::Hidden,
        };

        $setting = $item === null ? null : BranchMenuItem::query()->where('branch_id', $branch->id)->where('menu_item_id', $item->id)->first();
        $current = $setting === null ? Availability::Available : $setting->availability;

        // A dish the POS sends as available again comes back from sold out
        // or hidden; one the restaurant itself hid is hidden by the same
        // flag, so the POS's word wins: it is the POS menu.
        if ($current === $target && ($target !== Availability::OutOfStockUntilOpen || $setting?->out_of_stock_until === null)) {
            return;
        }

        if ($item === null && $target === Availability::Available) {
            return;
        }

        $plan->add('availability', match ($target) {
            Availability::Available => 'enable',
            Availability::OutOfStockUntilOpen => 'sold_out',
            Availability::Hidden => 'disable',
        }, ['external_id' => $externalId]);

        if ($apply && $item !== null) {
            BranchMenuItem::query()->updateOrCreate(
                ['branch_id' => $branch->id, 'menu_item_id' => $item->id],
                ['availability' => $target, 'out_of_stock_until' => null],
            );
        }
    }

    /**
     * The dish's option groups as the POS sends them: matched by external_id
     * within the dish; the POS's groups and options it no longer sends go.
     *
     * @param  list<array<string, mixed>>  $wanted
     */
    private function optionGroups(MenuPlan $plan, ?MenuItem $item, string $itemExternalId, array $wanted, bool $apply): void
    {
        $existing = $item === null ? collect() : $item->modifierGroups->filter(fn ($g) => $g->getAttribute('external_id') !== null)->keyBy('external_id');
        $keep = [];

        foreach ($wanted as $position => $row) {
            $keep[] = $row['external_id'];
            $options = array_values(array_filter((array) $row['options'], fn (array $o): bool => ($o['available'] ?? true) !== false));
            $min = (int) ($row['min_select'] ?? 0);
            $fields = [
                'name' => (string) $row['name'],
                'min_select' => $min,
                'max_select' => max($min, (int) ($row['max_select'] ?? 1)),
                'required' => $min > 0,
                'position' => $position,
            ];
            $context = ['item_external_id' => $itemExternalId];

            if (count($options) < count((array) $row['options'])) {
                $plan->warnings[] = __('Options cannot be sold out per branch yet: unavailable options of ":group" were left out of the dish.', ['group' => $fields['name']]);
            }

            $group = $existing->get($row['external_id']);
            if ($group === null) {
                $plan->add('option_groups', 'create', $context + ['external_id' => $row['external_id'], 'name' => $fields['name']]);
                $group = $apply && $item !== null ? MenuItemModifierGroup::create(['menu_item_id' => $item->id, 'external_id' => $row['external_id']] + $fields) : null;
            } else {
                $this->update($plan, 'option_groups', $group, (string) $row['external_id'], $fields, $apply, $context);
            }

            $this->options($plan, $group, $itemExternalId, (string) $row['external_id'], $options, $apply);
        }

        foreach ($existing as $externalId => $group) {
            if (! in_array((string) $externalId, $keep, true)) {
                $plan->add('option_groups', 'delete', ['item_external_id' => $itemExternalId, 'external_id' => (string) $externalId]);
                if ($apply) {
                    $group->delete();
                }
            }
        }
    }

    /** @param  list<array<string, mixed>>  $wanted */
    private function options(MenuPlan $plan, ?MenuItemModifierGroup $group, string $itemExternalId, string $groupExternalId, array $wanted, bool $apply): void
    {
        $existing = $group === null ? collect() : $group->modifiers()->whereNotNull('external_id')->get()->keyBy('external_id');
        $keep = [];
        $context = ['item_external_id' => $itemExternalId, 'group_external_id' => $groupExternalId];

        foreach ($wanted as $position => $row) {
            $keep[] = $row['external_id'];
            $fields = ['name' => (string) $row['name'], 'price_delta_centimes' => (int) ($row['price_centimes'] ?? 0), 'position' => $position];
            $option = $existing->get($row['external_id']);

            if ($option === null) {
                $plan->add('options', 'create', $context + ['external_id' => $row['external_id'], 'name' => $fields['name']]);
                if ($apply && $group !== null) {
                    MenuItemModifier::create(['menu_item_modifier_group_id' => $group->id, 'external_id' => $row['external_id']] + $fields);
                }
            } else {
                $this->update($plan, 'options', $option, (string) $row['external_id'], $fields, $apply, $context);
            }
        }

        foreach ($existing as $externalId => $option) {
            if (! in_array((string) $externalId, $keep, true)) {
                $plan->add('options', 'delete', $context + ['external_id' => (string) $externalId]);
                if ($apply) {
                    $option->delete();
                }
            }
        }
    }

    /**
     * Serving times (dayparts): replaced as a whole when sent.
     *
     * @param  list<array{weekday: int, starts_at: string, ends_at: string}>  $windows
     */
    private function schedule(MenuPlan $plan, string $kind, MenuCategory|MenuItem|null $model, string $externalId, array $windows, bool $apply): void
    {
        $column = $kind === 'category' ? 'menu_category_id' : 'menu_item_id';
        $normal = fn (iterable $rows): array => collect($rows)
            ->map(fn ($w): string => ((int) data_get($w, 'weekday')).'@'.substr((string) data_get($w, 'starts_at'), 0, 5).'-'.substr((string) data_get($w, 'ends_at'), 0, 5))
            ->sort()->values()->all();

        $current = $model === null ? [] : $normal(MenuAvailabilityWindow::query()->where($column, $model->id)->get());
        $target = $normal($windows);

        if ($current === $target) {
            return;
        }

        $plan->add('schedules', 'replace', ['kind' => $kind, 'external_id' => $externalId, 'from' => $current, 'to' => $target]);

        if ($apply && $model !== null) {
            MenuAvailabilityWindow::query()->where($column, $model->id)->delete();
            foreach ($windows as $window) {
                MenuAvailabilityWindow::create([
                    $column => $model->id,
                    'weekday' => (int) $window['weekday'],
                    'starts_at' => $window['starts_at'].':00',
                    'ends_at' => $window['ends_at'].':00',
                ]);
            }
        }
    }

    /**
     * The image URLs of the last applied push, so an unchanged URL is not
     * fetched again.
     *
     * @return array<string, string> external id => URL
     */
    private function previousImageUrls(PosConnection $connection): array
    {
        $last = PosMenuImport::query()->where('pos_connection_id', $connection->id)
            ->where('status', PosMenuImport::SUCCEEDED)->where('dry_run', false)
            ->orderByDesc('id')->first();

        $urls = [];
        foreach ((array) ($last?->payload['items'] ?? []) as $item) {
            if (isset($item['external_id'], $item['image_url']) && is_string($item['image_url'])) {
                $urls[(string) $item['external_id']] = $item['image_url'];
            }
        }

        return $urls;
    }

    /**
     * Fetches one image, pinned to the checked address, never through a
     * proxy, without following redirects, and no bigger than the limit.
     * A failure is a warning: the dish keeps its old photo.
     */
    private function fetchImage(int $itemId, string $url, MenuPlan $plan): void
    {
        if (! (bool) config('pos.menu.fetch_images', true)) {
            return;
        }

        $item = MenuItem::query()->find($itemId);
        $file = null;

        try {
            $target = $this->urls->target($url);
            $max = max(1, (int) config('pos.menu.image_max_bytes', 5_000_000));
            $response = Http::withOptions([
                'allow_redirects' => false,
                'proxy' => '',
                'curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:".(str_contains($target['ip'], ':') ? "[{$target['ip']}]" : $target['ip'])]],
                /*
                 * Read as it arrives, and no more than the limit (security
                 * review, December 2026). The whole answer used to be held
                 * in memory before its size was checked: an address that
                 * sent gigabytes for ten seconds took the worker down.
                 */
                'stream' => true,
            ])->timeout(10)->connectTimeout(5)->withUserAgent('TastyLife-Menu/1')->get($url);

            $body = '';
            if ($response->successful()) {
                $stream = $response->toPsrResponse()->getBody();
                while (! $stream->eof() && strlen($body) <= $max) {
                    $body .= $stream->read(min(65536, $max + 1 - strlen($body)));
                }
                $stream->close();
            }

            if (! $response->successful() || $body === '' || strlen($body) > $max) {
                throw new \RuntimeException($response->successful() ? 'too large or empty' : 'HTTP '.$response->status());
            }

            $file = tempnam(sys_get_temp_dir(), 'posimg');
            file_put_contents((string) $file, $body);

            if ($item !== null) {
                $this->images->replace($item, new UploadedFile((string) $file, 'menu.jpg', null, null, true));
            }
        } catch (Throwable $e) {
            Log::info('A POS menu image could not be fetched.', ['item' => $item?->public_id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            $plan->warnings[] = __('The image of ":name" could not be fetched; the dish keeps its old photo.', ['name' => (string) $item?->name]);
        } finally {
            if (is_string($file) && is_file($file)) {
                @unlink($file);
            }
        }
    }

    /** @return array<string, mixed> */
    public static function describe(PosMenuImport $import, bool $withDiff = true): array
    {
        return [
            'id' => $import->public_id,
            'status' => $import->status,
            'dry_run' => $import->dry_run,
            'summary' => $import->summary,
            'warnings' => $import->warnings ?? [],
            'errors' => $import->errors,
            'created_at' => $import->getAttribute('created_at')?->toIso8601String(),
            'started_at' => $import->started_at?->toIso8601String(),
            'finished_at' => $import->finished_at?->toIso8601String(),
        ] + ($withDiff ? ['diff' => $import->diff] : []);
    }
}

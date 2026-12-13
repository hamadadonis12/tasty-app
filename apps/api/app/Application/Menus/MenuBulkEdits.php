<?php

declare(strict_types=1);

namespace App\Application\Menus;

use App\Application\Audit\AuditLogger;
use App\Domain\Menus\Availability;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\User;
use App\Support\Csv;
use Illuminate\Support\Facades\DB;

/**
 * Changing many dishes at once (restaurant portal, "Menu table"): prices,
 * availability at this branch and categories, from the table or from a
 * spreadsheet.
 *
 * Always in two steps. plan() reads the wanted changes, checks every row and
 * says, row by row, what would change and what is wrong, without saving
 * anything. apply() saves a plan only when no row has a problem, all in one
 * transaction: half a price list is worse than none. Every change is audited
 * like a single edit.
 *
 * In a spreadsheet, prices are in the main unit (8500 or 8500.00 francs),
 * not centimes, and the category is its name.
 */
final class MenuBulkEdits
{
    public const MAX_ROWS = 500;

    public const CSV_COLUMNS = ['id', 'category', 'name', 'price', 'availability', 'description'];

    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rows  each: id?, name?, category_id? | category?, price_centimes? | price?, availability?, description?
     * @return array{rows: list<array<string, mixed>>, valid: bool, summary: array{update: int, create: int, unchanged: int, problems: int}}
     */
    public function plan(Branch $branch, array $rows, bool $canEditMenu, bool $canEditAvailability): array
    {
        $restaurantId = (int) $branch->getAttribute('restaurant_id');
        $categories = MenuCategory::where('restaurant_id', $restaurantId)->get(['id', 'public_id', 'name']);
        $byPublicId = $categories->keyBy('public_id');
        $byName = $categories->keyBy(fn (MenuCategory $c): string => mb_strtolower(trim((string) $c->getAttribute('name'))));
        $items = MenuItem::whereHas('category', fn ($q) => $q->where('restaurant_id', $restaurantId))
            ->with(['category:id,public_id,name', 'branchSettings' => fn ($q) => $q->where('branch_id', $branch->getKey())])
            ->get()->keyBy('public_id');

        $planned = [];
        $seen = [];
        $summary = ['update' => 0, 'create' => 0, 'unchanged' => 0, 'problems' => 0];

        if (count($rows) > self::MAX_ROWS) {
            return ['rows' => [['row' => 0, 'action' => 'error', 'changes' => [], 'errors' => [__('At most :count dishes at once.', ['count' => self::MAX_ROWS])]]],
                'valid' => false, 'summary' => ['update' => 0, 'create' => 0, 'unchanged' => 0, 'problems' => 1]];
        }

        foreach ($rows as $index => $row) {
            $number = (int) ($row['_row'] ?? $index + 1);
            $errors = [];
            $changes = [];
            $id = trim((string) ($row['id'] ?? ''));
            $item = $id === '' ? null : $items->get($id);

            if ($id !== '' && $item === null) {
                $errors[] = __('No dish on your menu has this id.');
            }
            if ($id !== '' && isset($seen[$id])) {
                $errors[] = __('This dish is on more than one row.');
            }
            $seen[$id !== '' ? $id : 'new-'.$index] = true;

            // Name
            if (array_key_exists('name', $row) && trim((string) $row['name']) !== '') {
                $name = mb_substr(trim((string) $row['name']), 0, 161);
                if (mb_strlen($name) > 160) {
                    $errors[] = __('A name can be at most 160 characters.');
                } elseif (($item === null || $name !== $item->name) && self::looksLikeFormula($name)) {
                    $errors[] = __('A name cannot start with = + - or @, because spreadsheets run such text as a formula. Remove that sign.');
                } elseif ($item === null || $name !== $item->name) {
                    $changes['name'] = [$item?->name, $name];
                }
            } elseif ($item === null && $id === '') {
                $errors[] = __('A new dish needs a name.');
            }

            // Price
            $price = $this->price($row, $errors);
            if ($price !== null && ($item === null || $price !== (int) $item->price_centimes)) {
                $changes['price_centimes'] = [$item?->price_centimes, $price];
            } elseif ($price === null && $item === null && $id === '' && ! array_key_exists('price', $row) && ! array_key_exists('price_centimes', $row)) {
                $errors[] = __('A new dish needs a price.');
            }

            // Category, by id from the table or by name from a spreadsheet.
            $category = null;
            if (! empty($row['category_id'])) {
                $category = $byPublicId->get((string) $row['category_id']);
                $category ?? $errors[] = __('Choose one of your categories.');
            } elseif (isset($row['category']) && trim((string) $row['category']) !== '') {
                $category = $byName->get(mb_strtolower(trim((string) $row['category'])));
                $category ?? $errors[] = __('There is no category called ":name". Create it first.', ['name' => trim((string) $row['category'])]);
            } elseif ($item === null && $id === '') {
                $errors[] = __('A new dish needs a category.');
            }
            if ($category !== null && ($item === null || (int) $category->getKey() !== (int) $item->menu_category_id)) {
                $changes['category'] = [$item?->getRelationValue('category')?->getAttribute('name'), $category->getAttribute('name')];
            }

            // Description
            if (array_key_exists('description', $row) && $row['description'] !== null) {
                $description = trim((string) $row['description']);
                if (mb_strlen($description) > 1000) {
                    $errors[] = __('A description can be at most 1000 characters.');
                } elseif (($item === null || $description !== (string) $item->description) && self::looksLikeFormula($description)) {
                    $errors[] = __('A description cannot start with = + - or @, because spreadsheets run such text as a formula. Remove that sign.');
                } elseif ($item === null || $description !== (string) $item->description) {
                    $changes['description'] = [$item?->description, $description === '' ? null : $description];
                }
            }

            // Availability at this branch
            if (isset($row['availability']) && trim((string) $row['availability']) !== '') {
                $wanted = Availability::tryFrom(trim((string) $row['availability']));
                if ($wanted === null) {
                    $errors[] = __('Availability must be available, out_of_stock_until_open or hidden.');
                } else {
                    // As it stands now: a hold whose opening has come is over (S5).
                    $current = $item?->branchSettings->first()?->effectiveAvailability() ?? Availability::Available;
                    if ($item === null || $wanted !== $current) {
                        $changes['availability'] = [$item === null ? null : $current->value, $wanted->value];
                    }
                }
            }

            $menuFields = array_intersect(array_keys($changes), ['name', 'price_centimes', 'category', 'description']);
            if ($menuFields !== [] && ! $canEditMenu) {
                $errors[] = __('You may change availability only. Prices, names and categories are for the owner.');
            }
            if (isset($changes['availability']) && ! $canEditAvailability) {
                $errors[] = __('You may not change availability.');
            }

            $action = $errors !== [] ? 'error' : ($item === null ? 'create' : ($changes === [] ? 'unchanged' : 'update'));
            $summary[$action === 'error' ? 'problems' : $action]++;

            $planned[] = [
                'row' => $number,
                'id' => $item?->public_id,
                'name' => $changes['name'][1] ?? $item->name ?? (string) ($row['name'] ?? ''),
                'action' => $action,
                'changes' => $changes,
                'errors' => $errors,
                '_category_id' => $category === null ? null : (int) $category->getKey(),
            ];
        }

        return ['rows' => $planned, 'valid' => $summary['problems'] === 0, 'summary' => $summary];
    }

    /**
     * Save a plan with no problems. Returns how many dishes changed.
     *
     * @param  array{rows: list<array<string, mixed>>, valid: bool}  $plan
     */
    public function apply(Branch $branch, array $plan, User $actor): int
    {
        if (! $plan['valid']) {
            return 0;
        }

        return DB::transaction(function () use ($branch, $plan, $actor): int {
            $changed = 0;

            foreach ($plan['rows'] as $row) {
                if (! in_array($row['action'], ['update', 'create'], true)) {
                    continue;
                }

                $changes = $row['changes'];
                $columns = [];
                foreach (['name', 'price_centimes', 'description'] as $field) {
                    if (isset($changes[$field])) {
                        $columns[$field] = $changes[$field][1];
                    }
                }
                if (isset($changes['category'])) {
                    $columns['menu_category_id'] = $row['_category_id'];
                }

                if ($row['action'] === 'create') {
                    $item = MenuItem::create($columns + ['position' => 0, 'allergens' => [], 'dietary' => []]);
                    $this->audit->record('menu.item_created', $item, $actor, 'bulk', null, $item->only(['name', 'price_centimes', 'menu_category_id']));
                } else {
                    $item = MenuItem::where('public_id', $row['id'])->lockForUpdate()->firstOrFail();
                    if ($columns !== []) {
                        $before = $item->only(array_keys($columns));
                        $item->forceFill($columns)->save();
                        $this->audit->record('menu.item_updated', $item, $actor, 'bulk', $before, $item->only(array_keys($columns)));
                    }
                }

                if (isset($changes['availability'])) {
                    $this->availability->set($branch, $item, Availability::from($changes['availability'][1]));
                    $this->audit->record('menu.item_availability_set', $item, $actor, 'bulk',
                        ['branch' => $branch->public_id, 'availability' => $changes['availability'][0]],
                        ['branch' => $branch->public_id, 'availability' => $changes['availability'][1]]);
                }

                $changed++;
            }

            return $changed;
        });
    }

    /**
     * Read an uploaded spreadsheet (CSV, comma or semicolon) into rows.
     *
     * @return list<array<string, mixed>>
     */
    public static function readCsv(string $contents): array
    {
        $contents = preg_replace('/^\x{FEFF}/u', '', $contents) ?? $contents;
        $lines = preg_split('/\r\n|\n|\r/', $contents) ?: [];
        $first = (string) ($lines[0] ?? '');
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);

        $header = null;
        $rows = [];
        $number = 0;
        while (($cells = fgetcsv($handle, null, $delimiter, '"', '\\')) !== false) {
            $number++;
            if ($cells === [null]) {
                continue;
            }
            // A spreadsheet-safe cell written by export() starts with an apostrophe.
            $cells = array_map(fn ($c): string => is_string($c) && str_starts_with($c, "'") ? substr($c, 1) : (string) $c, $cells);

            if ($header === null) {
                $header = array_map(fn (string $h): string => mb_strtolower(trim($h)), $cells);

                continue;
            }

            $row = ['_row' => $number];
            foreach ($header as $i => $column) {
                if (in_array($column, self::CSV_COLUMNS, true) && array_key_exists($i, $cells)) {
                    $row[$column] = $cells[$i];
                }
            }
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    /** The branch's menu as a spreadsheet to edit and import back. */
    public static function exportCsv(Branch $branch): string
    {
        $out = fopen('php://temp', 'r+');
        Csv::row($out, self::CSV_COLUMNS);

        $items = MenuItem::query()
            ->whereHas('category', fn ($q) => $q->where('restaurant_id', $branch->getAttribute('restaurant_id')))
            ->with(['category:id,name,position', 'branchSettings' => fn ($q) => $q->where('branch_id', $branch->getKey())])
            ->get()
            ->sortBy(fn (MenuItem $i): string => sprintf('%05d-%05d-%s', (int) $i->getRelationValue('category')?->getAttribute('position'), (int) $i->position, $i->name));

        foreach ($items as $item) {
            $setting = $item->branchSettings->first();
            Csv::row($out, [
                $item->public_id,
                (string) $item->getRelationValue('category')?->getAttribute('name'),
                $item->name,
                number_format((int) $item->price_centimes / 100, 2, '.', ''),
                ($setting instanceof BranchMenuItem ? $setting->effectiveAvailability() : Availability::Available)->value,
                (string) $item->description,
            ]);
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return "\u{FEFF}".$csv;
    }

    /**
     * Text a spreadsheet would run as a formula (staging report, S6). The
     * export already neutralises such cells (App\Support\Csv); an import
     * refuses new text like it, so "=HYPERLINK(...)" never becomes a dish
     * that the next person to open some other copy of the list would run.
     * Names already saved are left alone: re-importing an untouched export
     * changes nothing.
     */
    public static function looksLikeFormula(string $text): bool
    {
        return preg_match('/^\s*[=+\-@]/u', $text) === 1;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array<mixed>|string>  $errors  messages from __(), which may in theory be arrays
     */
    private function price(array $row, array &$errors): ?int
    {
        if (array_key_exists('price_centimes', $row) && $row['price_centimes'] !== null && $row['price_centimes'] !== '') {
            $value = filter_var($row['price_centimes'], FILTER_VALIDATE_INT);
            if ($value === false || $value < 0 || $value > 100000000) {
                $errors[] = __('Enter a price between 0 and 1 000 000.');

                return null;
            }

            return $value;
        }

        if (array_key_exists('price', $row) && trim((string) $row['price']) !== '') {
            // "8500", "8 500", "8500.00" or "8500,50".
            $text = str_replace([' ', "\u{00A0}"], '', trim((string) $row['price']));
            $text = preg_match('/^\d+,\d{1,2}$/', $text) === 1 ? str_replace(',', '.', $text) : $text;
            if (preg_match('/^\d+(\.\d{1,2})?$/', $text) !== 1 || (float) $text > 1000000) {
                $errors[] = __('Enter a price between 0 and 1 000 000.');

                return null;
            }

            return (int) round(((float) $text) * 100);
        }

        return null;
    }
}

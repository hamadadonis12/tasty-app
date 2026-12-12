<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Menus\MenuBulkEdits;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Editing many dishes at once (restaurant portal, "Menu table"): from the
 * table, or by importing a spreadsheet. Both answer with a row-by-row check
 * first ("dry_run"); nothing is saved while any row has a problem.
 */
final class MenuBulkController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(private readonly MenuBulkEdits $edits) {}

    /** Rows from the table: {items: [{id, price_centimes?, availability?, category_id?}], dry_run?} */
    public function update(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.MenuBulkEdits::MAX_ROWS],
            'items.*.id' => ['required', 'uuid'],
            'items.*.price_centimes' => ['sometimes', 'nullable', 'integer'],
            'items.*.availability' => ['sometimes', 'nullable', 'string', 'max:40'],
            'items.*.category_id' => ['sometimes', 'nullable', 'uuid'],
            'dry_run' => ['sometimes', 'boolean'],
        ]);

        return $this->run($request, $branch, $validated['items'], (bool) ($validated['dry_run'] ?? false));
    }

    /** A spreadsheet (CSV), as exported below. */
    public function import(Request $request, string $branch): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:1024', 'mimetypes:text/plain,text/csv,application/csv,application/vnd.ms-excel'],
            'dry_run' => ['sometimes', 'boolean'],
        ]);

        $rows = MenuBulkEdits::readCsv((string) file_get_contents((string) $request->file('file')?->getRealPath()));
        if ($rows === []) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['file' => [__('The file has no rows under its heading row.')]]);
        }

        return $this->run($request, $branch, $rows, $request->boolean('dry_run'));
    }

    public function export(Request $request, string $branch): Response
    {
        $model = $this->branchFor($request, $branch);
        $user = $this->user($request);
        if (! $user->hasPermissionTo(Permission::OwnerMenuManage->value) && ! $user->hasPermissionTo(Permission::OwnerInventoryManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        $name = 'menu-'.preg_replace('/[^a-z0-9]+/', '-', mb_strtolower((string) $model->name)).'.csv';

        return response(MenuBulkEdits::exportCsv($model), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
        ]);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function run(Request $request, string $branch, array $rows, bool $dryRun): JsonResponse
    {
        $model = $this->writableBranchFor($request, $branch);
        $user = $this->user($request);
        $canMenu = $user->hasPermissionTo(Permission::OwnerMenuManage->value);
        $canStock = $user->hasPermissionTo(Permission::OwnerInventoryManage->value);

        if (! $canMenu && ! $canStock) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        $plan = $this->edits->plan($model, $rows, $canMenu, $canStock);
        $public = array_map(fn (array $r): array => array_diff_key($r, ['_category_id' => true]), $plan['rows']);

        if (! $dryRun && ! $plan['valid']) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['rows' => $public, 'summary' => $plan['summary']],
                __('Nothing was saved: some rows have problems. Correct them and try again.'));
        }

        $saved = $dryRun ? 0 : $this->edits->apply($model, $plan, $user);

        return ApiResponse::data([
            'dry_run' => $dryRun,
            'valid' => $plan['valid'],
            'saved' => $saved,
            'summary' => $plan['summary'],
            'rows' => $public,
        ]);
    }
}

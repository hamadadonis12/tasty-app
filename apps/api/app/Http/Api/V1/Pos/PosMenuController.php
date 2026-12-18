<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Pos;

use App\Application\Integrations\PosMenuExport;
use App\Application\Integrations\PosMenuPush;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Jobs\RunPosMenuImport;
use App\Models\PosMenuImport;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POS API: menu push (docs/integrations/pos-api.md, "Menu push").
 */
#[Group('POS integration')]
final class PosMenuController extends Controller
{
    use ResolvesPosConnection;

    /**
     * Send the location's whole menu.
     *
     * Checked at once (422 when it is not valid), then applied in the
     * background: the answer (202) gives the import id; read its result from
     * GET .../menu/imports/{import}. `dry_run=true` returns what would change
     * and changes nothing; on a sandbox location every push is a dry run.
     */
    public function push(Request $request): JsonResponse
    {
        $connection = $this->connection($request);
        $branch = $this->branch($request);
        $menu = $request->validate(PosMenuPush::rules());
        $problems = PosMenuPush::problems($menu, $branch);

        if ($problems !== []) {
            throw DomainException::of(ErrorCode::ValidationFailed, $problems);
        }

        $dryRun = $request->boolean('dry_run') || $connection->isSandbox();

        $import = PosMenuImport::create([
            'pos_connection_id' => $connection->id,
            'status' => PosMenuImport::QUEUED,
            'dry_run' => $dryRun,
            'payload' => $menu,
        ]);

        RunPosMenuImport::dispatch($import->id);

        $fresh = $import->fresh() ?? $import;

        return ApiResponse::data(PosMenuPush::describe($fresh) + [
            'status_url' => url("/api/v1/pos/locations/{$connection->public_id}/menu/imports/{$import->public_id}"),
        ], status: 202);
    }

    /**
     * The menu as TastyLife holds it now, in the shape of a menu push.
     *
     * Every dish, also those made in the restaurant portal (`external_id`
     * null, left alone by a push); `id` is TastyLife's own id. Prices and
     * availability are this branch's: `available`, `hidden`, and
     * `sold_out_until` for a snoozed dish.
     */
    public function show(Request $request, PosMenuExport $export): JsonResponse
    {
        return ApiResponse::data($export->export($this->connection($request)));
    }

    /** The result of a menu push: queued, running, succeeded (with the diff) or failed (with the errors). */
    public function import(Request $request, string $location, string $import): JsonResponse
    {
        $model = PosMenuImport::query()->where('public_id', $import)->where('pos_connection_id', $this->connection($request)->id)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        return ApiResponse::data(PosMenuPush::describe($model));
    }
}

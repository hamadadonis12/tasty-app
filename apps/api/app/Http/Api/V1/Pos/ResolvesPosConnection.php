<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Pos;

use App\Models\Branch;
use App\Models\PartnerApp;
use App\Models\PosConnection;
use Illuminate\Http\Request;

/** The location the POS API middleware (AuthenticatePos) checked. */
trait ResolvesPosConnection
{
    protected function connection(Request $request): PosConnection
    {
        $connection = $request->attributes->get('pos_connection');
        assert($connection instanceof PosConnection);

        return $connection;
    }

    protected function branch(Request $request): Branch
    {
        return Branch::query()->with('restaurant')->findOrFail($this->connection($request)->branch_id);
    }

    protected function who(Request $request): string
    {
        $app = $request->attributes->get('partner_app');

        return 'POS: '.($app instanceof PartnerApp ? $app->name : 'integration');
    }
}

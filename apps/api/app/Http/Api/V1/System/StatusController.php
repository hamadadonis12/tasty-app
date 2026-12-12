<?php

declare(strict_types=1);

namespace App\Http\Api\V1\System;

use App\Application\Monitoring\StatusPage;
use App\Domain\Shared\ErrorCode;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The public status page's data, and the webhook Alertmanager feeds it
 * through (enterprise gaps A8; docs/ops/status-page.md).
 */
final class StatusController extends Controller
{
    public function __construct(private readonly StatusPage $status) {}

    /** GET /system/status: components and incident notes, for the status site. */
    public function show(): JsonResponse
    {
        return ApiResponse::data($this->status->public())->header('Cache-Control', 'public, max-age=30');
    }

    /**
     * Alertmanager's webhook. Reached only on the private network (its path
     * is under /admin, which Caddy and HideInternalRoutesOnPublicHost keep
     * off the internet) and only with STATUS_WEBHOOK_TOKEN; without the
     * setting it does not exist.
     */
    public function alerts(Request $request): JsonResponse
    {
        $token = (string) config('status_page.webhook_token');

        if ($token === '') {
            return ApiResponse::error(ErrorCode::NotFound);
        }

        if (! hash_equals($token, (string) $request->bearerToken())) {
            return ApiResponse::error(ErrorCode::Unauthenticated);
        }

        $request->validate(['alerts' => ['present', 'array', 'max:1000']]);

        return ApiResponse::data(['recorded' => $this->status->receiveAlerts(['alerts' => (array) $request->input('alerts')])]);
    }
}

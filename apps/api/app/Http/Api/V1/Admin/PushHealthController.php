<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Devices\PushHealth;
use App\Application\Devices\PushMonitor;
use App\Application\Devices\TestPush;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The admin Push health page (owner request, 13 Dec 2026): is the push
 * service running and set up, how many phones can receive pushes, what
 * happened to the last pushes and why, and a test notification to one
 * person.
 *
 * Platform settings territory: admin.feature.manage, which only Super admin
 * holds among the ready-made roles (AdminRole::SUPER_ADMIN_ONLY). A test
 * push reaches a real customer's or driver's phone.
 */
final class PushHealthController extends Controller
{
    use RequiresPermission;

    public function show(Request $request, PushHealth $health): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFeatureManage);

        return ApiResponse::data($health->report());
    }

    public function test(Request $request, TestPush $push): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFeatureManage);
        $validated = $request->validate([
            'app' => ['required', Rule::in(['customer', 'driver'])],
            'phone' => ['required_without:email', 'nullable', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/'],
            'email' => ['required_without:phone', 'nullable', 'string', 'email', 'max:190'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        return ApiResponse::data($push->send((string) $validated['app'], $validated['phone'] ?? null, $validated['email'] ?? null, $actor), status: 201);
    }

    /** What the phones made of one test push so far. */
    public function testResults(Request $request, string $notification, PushMonitor $monitor): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFeatureManage);

        return ApiResponse::data(['notification_id' => $notification, 'results' => $monitor->recent(20, $notification)]);
    }
}

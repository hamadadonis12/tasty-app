<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\LoyaltyLedger;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Goodwill points for a customer, from support (tracker G-129).
 *
 * The usual way to say sorry for a late or wrong order. Always with a reason,
 * always on the audit trail, capped per gift and per customer per thirty days
 * (config growth.goodwill), and safe to retry: the route requires an
 * Idempotency-Key, so a double click or a resent form gives once.
 */
final class CustomerGoodwillController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly LoyaltyLedger $loyalty,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request, string $customer): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminCustomerCredit);

        $validated = $request->validate([
            'points' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        $model = Customer::query()->where('public_id', $customer)->with('user')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        // An erased account cannot spend points; giving them would only
        // inflate the ledger.
        if ($model->getAttribute('user_id') === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'customer' => [__('This account was deleted. Points cannot be given to it.')],
            ]);
        }

        $reason = trim($validated['reason']);

        $entry = DB::transaction(function () use ($model, $validated, $reason, $request) {
            $entry = $this->loyalty->goodwill($model, (int) $validated['points'], $request->user(), $reason);

            $this->audit->record(
                action: 'customer.goodwill_points_given',
                subject: $model,
                actor: $request->user(),
                reason: $reason,
                after: ['points' => (int) $validated['points'], 'entry' => $entry->getAttribute('public_id')],
            );

            return $entry;
        });

        return ApiResponse::data([
            'id' => $entry->getAttribute('public_id'),
            'points' => (int) $entry->getAttribute('points'),
            'balance' => $this->loyalty->balanceFor($model),
        ], status: 201);
    }
}

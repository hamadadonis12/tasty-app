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
 * always on the audit trail, capped per gift, per customer per thirty days
 * and per administrator per day (config growth.goodwill), and safe to retry: the route requires an
 * Idempotency-Key, so a double click or a resent form gives once. Refused
 * for a deleted account (ACCOUNT_DELETED; LoyaltyLedger::goodwill).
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

        $reason = trim($validated['reason']);

        try {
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
        } catch (DomainException $e) {
            // An administrator reaching their own daily limit is worth a
            // look (NF-167): kept on the trail, outside the refused gift's
            // rolled-back transaction.
            if (($e->details['limit'] ?? null) === 'per_administrator') {
                $this->audit->record(
                    action: 'customer.goodwill_refused',
                    subject: $model,
                    actor: $request->user(),
                    reason: $reason,
                    after: [
                        'points' => (int) $validated['points'],
                        'limit' => 'per_administrator',
                        'given_last_24_hours' => (int) ($e->details['given_last_24_hours'] ?? 0),
                    ],
                );
            }

            throw $e;
        }

        return ApiResponse::data([
            'id' => $entry->getAttribute('public_id'),
            'points' => (int) $entry->getAttribute('points'),
            'balance' => $this->loyalty->balanceFor($model),
        ], status: 201);
    }
}

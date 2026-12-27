<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Cities\CityDirectory;
use App\Application\Settings\PlatformRules;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Cities, team and settings as the portal redesign draws it (Dec 2026):
 * one city's delivery zones with their fee and any busy fee now, the rules
 * every portal follows (as this server runs them), and the services
 * TastyLife depends on. The team and the audit log come from their own
 * endpoints, each behind its own permission.
 */
final class PlatformBoardController extends Controller
{
    use RequiresPermission;

    /**
     * Change the rules every portal follows (the page's "Edit"). The refund
     * limit also needs the finance permission. Audited with the old values.
     */
    public function rules(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFeatureManage);
        $validated = $request->validate([
            'refund_limit_minor' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'no_driver_cancel_minutes' => ['nullable', 'integer', 'min:10', 'max:240'],
        ]);
        $changes = [];
        if (isset($validated['refund_limit_minor'])) {
            $this->requirePermission($request, Permission::AdminFinanceManage);
            $changes['refund_limit_minor'] = ['CDF' => (int) $validated['refund_limit_minor']];
        }
        if (isset($validated['no_driver_cancel_minutes'])) {
            $changes['no_driver_cancel_minutes'] = (int) $validated['no_driver_cancel_minutes'];
        }
        if ($changes === []) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['rules' => [__('Change at least one rule.')]]);
        }
        $rules = app(PlatformRules::class)->change($changes, $request->user());

        return ApiResponse::data(['refund_approval_minor' => (int) ($rules['refund_limit_minor']['CDF'] ?? 0), 'no_driver_cancel_minutes' => $rules['no_driver_cancel_minutes']]);
    }

    public function __invoke(Request $request): JsonResponse
    {
        $this->requireAnyPermission($request, Permission::AdminCityManage, Permission::AdminFeatureManage, Permission::AdminAdministratorManage, Permission::AdminAuditView);
        $f = $request->validate(['city' => ['nullable', 'uuid']]);
        $directory = app(CityDirectory::class);
        $city = isset($f['city'])
            ? City::query()->where('public_id', $f['city'])->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound))
            : $directory->default();

        $fees = DB::table('delivery_fee_rules')->where('active', true)->whereNotNull('delivery_zone_id')
            ->orderByDesc('id')->get(['delivery_zone_id', 'base_fee_centimes', 'currency'])->unique('delivery_zone_id')->keyBy('delivery_zone_id');
        $busy = DB::table('busy_fee_rules')->where('active', true)->where(fn ($q) => $q->whereNull('city_id')->orWhere('city_id', $city->id))
            ->get(['name', 'days', 'starts_at', 'ends_at', 'surcharge_type', 'surcharge_value', 'currency']);
        $now = now($directory->timezone((int) $city->id));
        $minutes = $now->hour * 60 + $now->minute;
        $busyNow = $busy->first(function ($r) use ($now, $minutes): bool {
            $days = array_map('intval', (array) (json_decode((string) $r->days, true) ?? []));
            [$sh, $sm] = array_map('intval', explode(':', substr((string) $r->starts_at, 0, 5)) + [0, 0]);
            [$eh, $em] = array_map('intval', explode(':', substr((string) $r->ends_at, 0, 5)) + [0, 0]);

            return ($days === [] || in_array($now->isoWeekday(), $days, true)) && $minutes >= $sh * 60 + $sm && $minutes < $eh * 60 + $em;
        });

        $push = DB::table('push_results')->where('created_at', '>=', now()->subDay())
            ->selectRaw("count(*) as n, count(*) filter (where status not in ('delivered', 'sent', 'unregistered')) as failed")->first();
        $limit = config('dispatch.cash_limit.limit_minor');

        return ApiResponse::data([
            'city' => ['id' => (string) $city->public_id, 'name' => (string) $city->getAttribute('name')],
            'zones' => DB::table('delivery_zones')->where('city_id', $city->id)->orderBy('name')->get(['id', 'public_id', 'name', 'active'])
                ->map(fn ($z): array => [
                    'id' => (string) $z->public_id,
                    'name' => (string) $z->name,
                    'active' => (bool) $z->active,
                    'fee_minor' => isset($fees[$z->id]) ? (int) $fees[$z->id]->base_fee_centimes : null,
                ])->values()->all(),
            'busy_fee' => $busyNow === null ? null : ['name' => (string) $busyNow->name, 'type' => (string) $busyNow->surcharge_type, 'value' => (int) $busyNow->surcharge_value],
            'rules' => [
                'refund_approval_minor' => OrderCancelController::limitFor('CDF'),
                'no_driver_cancel_minutes' => app(PlatformRules::class)->noDriverCancelMinutes(),
                'driver_cash_limit_minor' => $limit === null ? null : (int) $limit,
                'wallet_topups' => (bool) config('wallet.topups_enabled', false),
                'settlement_weekday' => (int) config('settlements.weekday', 1),
                'environment' => (string) config('app.env'),
            ],
            'services' => [
                'push' => (int) $push->n === 0 ? 'quiet' : ((int) $push->failed / (int) $push->n > 0.2 ? 'failing' : 'working'),
                'sms' => config('services.sms.driver') === 'africastalking' && (string) config('services.africastalking.api_key') !== '' ? 'working' : 'not_set_up',
                'mobile_money' => config('payments.gateway') === 'simulated' ? 'test_mode' : 'working',
            ],
        ]);
    }
}

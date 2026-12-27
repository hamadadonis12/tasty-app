<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\CityDirectory;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Restaurant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The tabs of one restaurant's admin page that the portal redesign adds
 * (Dec 2026): its menu, its money, its reviews and its audit log, read
 * only; and a branch added by TastyLife for the restaurant.
 */
final class RestaurantDetailsController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public const PARTS = ['menu', 'money', 'reviews', 'audit'];

    public function show(Request $request, string $restaurant, string $part): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);
        $model = $this->restaurant($restaurant);

        return ApiResponse::data(match ($part) {
            'menu' => $this->menu($model),
            'money' => $this->money($model),
            'reviews' => $this->reviews($model),
            default => $this->audit($model),
        });
    }

    /** A branch added by TastyLife, as the owner would add it in onboarding. */
    public function storeBranch(Request $request, string $restaurant): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);
        $model = $this->restaurant($restaurant);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:255'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'public_phone' => ['nullable', 'string', 'max:32'],
            'preparation_minutes' => ['nullable', 'integer', 'between:5,180'],
        ]);
        $cities = app(CityDirectory::class);
        $cityId = $model->getAttribute('city_id');

        $branch = Branch::create([
            'restaurant_id' => $model->id,
            'name' => $validated['name'],
            'address' => $validated['address'],
            'city_id' => $cityId,
            'lat' => (float) $validated['lat'],
            'lng' => (float) $validated['lng'],
            'timezone' => $cities->timezone($cityId === null ? null : (int) $cityId),
            'status' => 'active',
            'preparation_minutes' => (int) ($validated['preparation_minutes'] ?? 20),
            'public_phone' => $validated['public_phone'] ?? null,
        ]);
        app(AuditLogger::class)->record('branch.created', $branch, $request->user(), after: ['name' => $branch->name, 'restaurant' => $model->name, 'by' => 'tastylife']);

        return ApiResponse::data(['id' => (string) $branch->public_id, 'name' => (string) $branch->name], status: 201);
    }

    private function restaurant(string $id): Restaurant
    {
        return $this->inAdminCities(Restaurant::query(), 'city_id')->where('public_id', $id)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /** @return array<string, mixed> */
    private function menu(Restaurant $r): array
    {
        $categories = DB::table('menu_categories')->where('restaurant_id', $r->id)->whereNull('deleted_at')->orderBy('position')->get(['id', 'name']);
        $items = DB::table('menu_items')->whereIn('menu_category_id', $categories->pluck('id'))->whereNull('deleted_at')->orderBy('position')
            ->get(['id', 'public_id', 'menu_category_id', 'name', 'price_centimes', 'image_path', 'asset_key', 'updated_at']);
        $soldOut = DB::table('branch_menu_items')->join('branches', 'branches.id', '=', 'branch_menu_items.branch_id')
            ->whereIn('branch_menu_items.menu_item_id', $items->pluck('id'))
            ->where(fn ($q) => $q->where('branch_menu_items.out_of_stock_until', '>', now())->orWhere('branch_menu_items.availability', 'out_of_stock_until_open'))
            ->get(['branch_menu_items.menu_item_id', 'branches.name'])->groupBy('menu_item_id');

        return [
            'currency' => (string) ($r->currency ?? 'CDF'),
            'categories' => $categories->map(fn ($c): array => [
                'name' => (string) $c->name,
                'items' => $items->where('menu_category_id', $c->id)->map(fn ($i): array => [
                    'id' => (string) $i->public_id,
                    'name' => (string) $i->name,
                    'price_minor' => (int) $i->price_centimes,
                    'photo' => $i->image_path !== null || $i->asset_key !== null,
                    'sold_out_at' => $soldOut->get($i->id)?->pluck('name')->values()->all() ?? [],
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function money(Restaurant $r): array
    {
        $statements = DB::table('settlement_statements')->where('party_type', 'restaurant')->where('restaurant_id', $r->id)
            ->orderByDesc('period_end')->limit(8)
            ->get(['public_id', 'number', 'period_start', 'period_end', 'gross_minor', 'commission_minor', 'adjustments_minor', 'net_minor', 'status', 'paid_at', 'currency']);
        $waiting = DB::table('settlement_adjustments')->where('party_type', 'restaurant')->where('restaurant_id', $r->id)->whereNull('settlement_statement_id')
            ->orderByDesc('id')->limit(10)->get(['amount_minor', 'reason_code', 'note', 'created_at', 'currency']);

        return [
            'statements' => $statements->map(fn ($s): array => [
                'id' => (string) $s->public_id,
                'number' => (string) $s->number,
                'from' => (string) $s->period_start,
                'to' => (string) $s->period_end,
                'sales_minor' => (int) $s->gross_minor,
                'commission_minor' => (int) $s->commission_minor,
                'adjustments_minor' => (int) $s->adjustments_minor,
                'net_minor' => (int) $s->net_minor,
                'status' => (string) $s->status,
                'paid_at' => $s->paid_at === null ? null : CarbonImmutable::parse($s->paid_at)->toIso8601String(),
                'currency' => (string) $s->currency,
            ])->values()->all(),
            'next_statement' => $waiting->map(fn ($a): array => [
                'amount_minor' => (int) $a->amount_minor,
                'reason' => (string) $a->reason_code,
                'note' => $a->note,
                'at' => CarbonImmutable::parse($a->created_at)->toIso8601String(),
                'currency' => (string) $a->currency,
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function reviews(Restaurant $r): array
    {
        $rows = DB::table('order_ratings')->leftJoin('customers', 'customers.id', '=', 'order_ratings.customer_id')
            ->leftJoin('branches', 'branches.id', '=', 'order_ratings.branch_id')
            ->where('order_ratings.restaurant_id', $r->id)->whereNotNull('order_ratings.restaurant_score')
            ->orderByDesc('order_ratings.id')->limit(30)
            ->get(['order_ratings.public_id', 'order_ratings.restaurant_score', 'order_ratings.comment', 'order_ratings.status', 'order_ratings.reply',
                'order_ratings.reported_at', 'order_ratings.created_at', 'customers.name as customer', 'branches.name as branch']);

        return [
            'average' => $r->rating_count > 0 ? round((int) $r->rating_total / (int) $r->rating_count, 1) : null,
            'count' => (int) $r->rating_count,
            'rows' => $rows->map(fn ($x): array => [
                'id' => (string) $x->public_id,
                'stars' => (int) $x->restaurant_score,
                'comment' => $x->comment,
                // First name and initial only (as the restaurant sees it).
                'customer' => self::shortName($x->customer),
                'branch' => $x->branch,
                'status' => (string) $x->status,
                'reply' => $x->reply,
                'reported' => $x->reported_at !== null,
                'at' => CarbonImmutable::parse($x->created_at)->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function audit(Restaurant $r): array
    {
        $branchIds = DB::table('branches')->where('restaurant_id', $r->id)->pluck('id');
        $rows = DB::table('audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.actor_id')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('audit_logs.subject_type', Restaurant::class)->where('audit_logs.subject_id', $r->id))
                ->orWhere(fn ($w) => $w->where('audit_logs.subject_type', Branch::class)->whereIn('audit_logs.subject_id', $branchIds)))
            ->orderByDesc('audit_logs.id')->limit(40)
            ->get(['audit_logs.public_id', 'audit_logs.action', 'audit_logs.reason', 'audit_logs.created_at', 'audit_logs.subject_type', 'users.name as actor']);

        return ['rows' => $rows->map(fn ($a): array => [
            'id' => (string) $a->public_id,
            'action' => (string) $a->action,
            'actor' => $a->actor,
            'reason' => $a->reason,
            'on_branch' => $a->subject_type === Branch::class,
            'at' => CarbonImmutable::parse($a->created_at)->toIso8601String(),
        ])->values()->all()];
    }

    private static function shortName(?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        return isset($parts[1]) ? $parts[0].' '.mb_strtoupper(mb_substr($parts[1], 0, 1)).'.' : $parts[0];
    }
}

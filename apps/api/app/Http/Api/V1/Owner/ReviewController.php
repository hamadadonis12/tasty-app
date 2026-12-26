<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Ratings\OrderRatings;
use App\Application\Ratings\ReviewReplies;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\OrderRating;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Customers' reviews for a branch (restaurant portal, "Reviews"): reading
 * them, answering in public, and reporting abusive ones.
 *
 * Reading needs the reports or the menu permission; answering and reporting
 * speak for the restaurant, so they need the menu permission.
 */
final class ReviewController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(private readonly ReviewReplies $replies) {}

    public function index(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'score' => ['nullable', 'integer', 'between:1,5'],
            'filter' => ['nullable', Rule::in(['all', 'with_comment', 'unanswered', 'reported'])],
        ]);

        $user = $this->user($request);
        if (! $user->hasPermissionTo(Permission::OwnerReportView->value) && ! $user->hasPermissionTo(Permission::OwnerMenuManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        $branchIds = $branch === 'all'
            ? app(RestaurantAccess::class)->branchIdsFor($user)
            : [(int) $this->branchFor($request, $branch)->getKey()];

        $filter = $validated['filter'] ?? 'all';
        $base = OrderRating::whereIn('branch_id', $branchIds)->where('status', 'published');

        $ratings = (clone $base)
            ->when(isset($validated['score']), fn ($q) => $q->where('restaurant_score', (int) $validated['score']))
            ->when($filter === 'with_comment', fn ($q) => $q->whereNotNull('comment'))
            ->when($filter === 'unanswered', fn ($q) => $q->whereNotNull('comment')->whereNull('reply'))
            ->when($filter === 'reported', fn ($q) => $q->whereNotNull('reported_at'))
            ->with(['order:id,reference', 'branch:id,name', 'customer:id,name'])
            ->orderByDesc('id')
            ->paginate(25);

        $ratings->setCollection($ratings->getCollection()->map(fn (OrderRating $r): array => self::present($r)));

        $summary = (clone $base)->selectRaw('count(*) as n, coalesce(sum(restaurant_score), 0) as total')
            ->selectRaw('count(*) filter (where comment is not null and reply is null) as unanswered')->toBase()->first();
        $stars = (clone $base)->selectRaw('restaurant_score as score, count(*) as n')->groupBy('restaurant_score')->toBase()->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->score => (int) $row->n]);

        return ApiResponse::paginated($ratings, meta: [
            'summary' => OrderRatings::summary((int) ($summary->n ?? 0), (int) ($summary->total ?? 0)) + [
                'unanswered' => (int) ($summary->unanswered ?? 0),
                'by_score' => collect(range(1, 5))->mapWithKeys(fn (int $s): array => [(string) $s => (int) ($stars[$s] ?? 0)])->all(),
            ],
            'report_reasons' => OrderRatings::MODERATION_CODES,
            'reply_max_length' => ReviewReplies::MAX_LENGTH,
            'read_only' => $branch === 'all',
        ]);
    }

    public function reply(Request $request, string $branch, string $rating): JsonResponse
    {
        $validated = $request->validate(['reply' => ['required', 'string', 'max:2000']]);
        [$model, $user] = $this->writable($request, $branch, $rating);

        return ApiResponse::data(self::present($this->replies->reply($model, $validated['reply'], $user)));
    }

    public function removeReply(Request $request, string $branch, string $rating): JsonResponse
    {
        [$model, $user] = $this->writable($request, $branch, $rating);

        return ApiResponse::data(self::present($this->replies->removeReply($model, $user)));
    }

    public function report(Request $request, string $branch, string $rating): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', Rule::in(OrderRatings::MODERATION_CODES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        [$model, $user] = $this->writable($request, $branch, $rating);

        return ApiResponse::data(self::present($this->replies->report($model, $validated['reason'], $validated['note'] ?? null, $user)));
    }

    /** @return array{0: OrderRating, 1: User} */
    private function writable(Request $request, string $branch, string $rating): array
    {
        $model = $this->writableBranchFor($request, $branch);
        $user = $this->user($request);

        if (! $user->hasPermissionTo(Permission::OwnerMenuManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        $record = OrderRating::where('public_id', $rating)->where('branch_id', $model->getKey())
            ->with(['order:id,reference', 'branch:id,name', 'customer:id,name'])->first();

        if ($record === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return [$record, $user];
    }

    /** @return array<string, mixed> */
    public static function present(OrderRating $r): array
    {
        $branch = $r->getRelationValue('branch');

        return [
            'id' => $r->getAttribute('public_id'),
            'order_reference' => $r->getRelationValue('order')?->getAttribute('reference'),
            // "Marie K.": a first name and an initial, enough to answer warmly.
            'customer' => self::shortName($r->getRelationValue('customer')?->getAttribute('name')),
            'branch' => $branch instanceof Branch ? $branch->name : null,
            'score' => (int) $r->getAttribute('restaurant_score'),
            'comment' => $r->getAttribute('comment'),
            'created_at' => $r->getAttribute('created_at')?->toIso8601String(),
            'reply' => $r->getAttribute('reply'),
            'replied_at' => $r->getAttribute('replied_at')?->toIso8601String(),
            'reported' => $r->getAttribute('reported_at') !== null,
            'report_reason' => $r->getAttribute('report_reason'),
        ];
    }

    private static function shortName(?string $name): ?string
    {
        $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
        if (($parts[0] ?? '') === '') {
            return null;
        }

        return isset($parts[1]) ? $parts[0].' '.mb_strtoupper(mb_substr($parts[1], 0, 1)).'.' : $parts[0];
    }
}

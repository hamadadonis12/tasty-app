<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Notifications\Broadcasts;
use App\Domain\Accounts\Permission;
use App\Domain\Providers\PushSender;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Broadcast;
use App\Models\City;
use App\Models\User;
use App\Support\Localized;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Messages to many customers or drivers (tracker G-127, #51).
 *
 * Write it in English and French, choose who receives it, see how many
 * people that is, send. Sending is limited (a few a day per audience, and
 * per administrator by the route's rate limit) and every message is on the
 * audit trail; the history shows how many people and phones each reached.
 */
final class BroadcastController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly Broadcasts $broadcasts) {}

    /** The messages sent so far, newest first. */
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminBroadcastSend);
        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        $page = Broadcast::query()->with('city')->orderByDesc('id')
            ->paginate(min((int) $request->integer('per_page', 20), 100));

        $senders = User::query()->whereIn('id', collect($page->items())->pluck('created_by')->filter()->unique()->all())
            ->pluck('name', 'id')->all();

        $page->setCollection($page->getCollection()->map(fn (Broadcast $b): array => [
            'id' => $b->getAttribute('public_id'),
            'audience' => $b->getAttribute('audience'),
            'kind' => $b->getAttribute('kind'),
            'city' => $b->getRelationValue('city')?->getAttribute('name'),
            'title_en' => $b->getAttribute('title_en'),
            'body_en' => $b->getAttribute('body_en'),
            'title_fr' => $b->getAttribute('title_fr'),
            'body_fr' => $b->getAttribute('body_fr'),
            ...Localized::present($b, ['title', 'body']),
            'status' => $b->getAttribute('status'),
            'expected_recipients' => (int) $b->getAttribute('expected_recipients'),
            'recipients' => (int) $b->getAttribute('recipients'),
            'phones' => (int) $b->getAttribute('phones'),
            'sent_by' => $senders[(int) $b->getAttribute('created_by')] ?? null,
            'created_at' => $b->getAttribute('created_at')?->toIso8601String(),
            'finished_at' => $b->getAttribute('finished_at')?->toIso8601String(),
            // When a batch last moved it on, and whether it has stopped doing
            // so: only a failed or stalled message may be resumed (NF-165).
            'progress_at' => $b->getAttribute('progress_at')?->toIso8601String(),
            'stalled' => $b->isStalled(),
        ]));

        return ApiResponse::paginated($page);
    }

    /**
     * How many people a message would reach now, and how many of them have
     * the app on a phone that can show a notification.
     */
    public function preview(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminBroadcastSend);

        $validated = $request->validate(self::audienceRules());
        $city = $this->city($validated['city_id'] ?? null);

        return ApiResponse::data($this->broadcasts->preview($validated['audience'], (string) ($validated['kind'] ?? 'offers'), $city) + [
            'kind' => Broadcasts::kindFor($validated['audience'], (string) ($validated['kind'] ?? 'offers')),
            // Whether this server can send notifications to phones at all
            // (staging report, S8): without it every phone count is 0.
            'push_configured' => app(PushSender::class)->isConfigured(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminBroadcastSend);

        $validated = $request->validate(self::audienceRules() + [
            // Short enough for a phone's notification banner.
            'title_en' => ['required', 'string', 'min:3', 'max:80'],
            'body_en' => ['required', 'string', 'min:3', 'max:240'],
            'title_fr' => ['required', 'string', 'min:3', 'max:80'],
            'body_fr' => ['required', 'string', 'min:3', 'max:240'],
            // Lingala, Swahili, Tshiluba: optional; a reader whose own is
            // left empty gets the French.
            ...Localized::rules(['title' => 80, 'body' => 240]),
        ]);

        $broadcast = $this->broadcasts->send([
            'audience' => $validated['audience'],
            'kind' => (string) ($validated['kind'] ?? 'offers'),
            'title_en' => trim($validated['title_en']),
            'body_en' => trim($validated['body_en']),
            'title_fr' => trim($validated['title_fr']),
            'body_fr' => trim($validated['body_fr']),
            ...Localized::values($validated, ['title', 'body']),
        ], $this->city($validated['city_id'] ?? null), $request->user());

        return ApiResponse::data([
            'id' => $broadcast->getAttribute('public_id'),
            'status' => $broadcast->getAttribute('status'),
            'expected_recipients' => (int) $broadcast->getAttribute('expected_recipients'),
        ], status: 202);
    }

    /**
     * Carry on with a message that stopped (failed, or stalled: still
     * "sending" but no progress for a while), from the last person it
     * reached (review M1). A message still making progress is refused (409).
     */
    public function resume(Request $request, string $broadcast): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminBroadcastSend);

        $model = Broadcast::query()->where('public_id', $broadcast)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $model = $this->broadcasts->resume($model, $request->user());

        return ApiResponse::data([
            'id' => $model->getAttribute('public_id'),
            'status' => $model->getAttribute('status'),
            'recipients' => (int) $model->getAttribute('recipients'),
        ], status: 202);
    }

    /** @return array<string, array<int, string>> */
    private static function audienceRules(): array
    {
        return [
            'audience' => ['required', 'string', 'in:customers,drivers'],
            // offers: only customers who turned offers on; service: news
            // about the service itself, for everyone. Drivers: always service.
            'kind' => ['nullable', 'string', 'in:offers,service'],
            // Leave out for every city.
            'city_id' => ['nullable', 'uuid'],
        ];
    }

    private function city(?string $publicId): ?City
    {
        return $publicId === null
            ? null
            : City::query()->where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }
}

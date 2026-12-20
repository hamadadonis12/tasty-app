<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Notifications\CampaignAttribution;
use App\Application\Notifications\CampaignAudience;
use App\Application\Notifications\Campaigns;
use App\Application\Notifications\CampaignTemplates;
use App\Application\Notifications\SegmentRules;
use App\Domain\Accounts\Permission;
use App\Domain\Providers\PushSender;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\MarketingCampaign;
use App\Models\MarketingRun;
use App\Models\MarketingSegment;
use App\Models\MarketingVariant;
use App\Models\User;
use App\Support\Localized;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Marketing: customer segments and campaigns (close-out: marketing and push).
 *
 * Everything here needs admin.marketing.manage. Launching a campaign also
 * needs admin.broadcast.send - writing to thousands of phones is the bigger
 * step - and so does resuming one. Every change is audited (Campaigns).
 */
final class MarketingController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly Campaigns $campaigns,
        private readonly CampaignAudience $audience,
        private readonly CampaignAttribution $attribution,
        private readonly AuditLogger $audit,
        private readonly CampaignTemplates $templates,
    ) {}

    // --- Segments --------------------------------------------------------

    public function segments(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);

        $segments = MarketingSegment::query()->whereNull('archived_at')->orderBy('name')->get();

        return ApiResponse::data($segments->map(fn (MarketingSegment $s): array => $this->segment($s))->values()->all());
    }

    /** How many customers these rules pick now: the live count. */
    public function preview(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        $validated = $request->validate(SegmentRules::validation());

        return ApiResponse::data($this->campaigns->preview((array) ($validated['rules'] ?? [])) + [
            // Without a push service every phone count is 0 (staging report, S8).
            'push_configured' => app(PushSender::class)->isConfigured(),
        ]);
    }

    public function storeSegment(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        $validated = $request->validate(['name' => ['required', 'string', 'min:2', 'max:80']] + SegmentRules::validation());

        $segment = MarketingSegment::create([
            'name' => trim($validated['name']),
            'rules' => SegmentRules::normalise((array) ($validated['rules'] ?? [])),
            'created_by' => $request->user()?->getKey(),
            'updated_by' => $request->user()?->getKey(),
        ]);
        $this->audit->record('marketing.segment_created', $segment, $request->user(), after: ['name' => $segment->getAttribute('name'), 'rules' => $segment->rules]);

        return ApiResponse::data($this->segment($segment), status: 201);
    }

    public function updateSegment(Request $request, string $segment): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        $validated = $request->validate(['name' => ['required', 'string', 'min:2', 'max:80']] + SegmentRules::validation());
        $model = $this->findSegment($segment);

        $before = ['name' => $model->getAttribute('name'), 'rules' => $model->rules];
        $model->forceFill([
            'name' => trim($validated['name']),
            'rules' => SegmentRules::normalise((array) ($validated['rules'] ?? [])),
            'updated_by' => $request->user()?->getKey(),
        ])->save();
        $this->audit->record('marketing.segment_updated', $model, $request->user(), before: $before, after: ['name' => $model->getAttribute('name'), 'rules' => $model->rules]);

        return ApiResponse::data($this->segment($model));
    }

    /** Archived, not deleted: campaigns that used it keep pointing at it. */
    public function archiveSegment(Request $request, string $segment): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        $model = $this->findSegment($segment);

        $inUse = MarketingCampaign::query()->where('segment_id', $model->getKey())->whereIn('status', ['draft', 'scheduled', 'running', 'paused'])->exists();
        if ($inUse) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['segment' => [__('A campaign that is not finished uses this segment.')]]);
        }

        $model->forceFill(['archived_at' => now()])->save();
        $this->audit->record('marketing.segment_archived', $model, $request->user());

        return ApiResponse::noContent();
    }

    // --- Campaigns -------------------------------------------------------

    public function campaigns(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', 'string', 'in:draft,scheduled,running,paused,completed,cancelled'],
        ]);

        $page = MarketingCampaign::query()->with('segment')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->orderByDesc('id')
            ->paginate(min((int) $request->integer('per_page', 20), 100));

        $counts = $this->counts(array_map(fn (MarketingCampaign $c): int => (int) $c->getKey(), $page->items()));

        $page->setCollection($page->getCollection()->map(fn (MarketingCampaign $c): array => $this->campaign($c) + [
            'totals' => $this->sumCounts($counts[(int) $c->getKey()] ?? []),
        ]));

        return ApiResponse::paginated($page);
    }

    public function show(Request $request, string $campaign): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        $model = $this->find($campaign)->load(['variants', 'segment']);

        $counts = $this->counts([(int) $model->getKey()])[(int) $model->getKey()] ?? [];
        $orders = $this->attribution->ordersWithin((int) $model->getKey(), 24);

        $variants = $model->variants->map(fn (MarketingVariant $v): array => $this->variant($v) + [
            'results' => $this->results($counts[(int) $v->getKey()] ?? [], $orders[(int) $v->getKey()] ?? null),
        ])->values()->all();

        $runs = MarketingRun::query()->where('campaign_id', $model->getKey())->orderByDesc('id')->limit(20)->get()
            ->map(fn (MarketingRun $r): array => [
                'id' => $r->getAttribute('public_id'),
                'status' => $r->getAttribute('status'),
                'audience' => (int) $r->getAttribute('audience'),
                'started_at' => $r->getAttribute('started_at')?->toIso8601String(),
                'finished_at' => $r->getAttribute('finished_at')?->toIso8601String(),
            ])->all();

        $all = $this->results($this->sumCounts($counts), $this->sumOrders($orders));

        return ApiResponse::data($this->campaign($model) + ['variants' => $variants, 'results' => $all, 'runs' => $runs]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        $campaign = $this->campaigns->create($request->validate(self::campaignRules()), $request->user());

        return ApiResponse::data($this->campaign($campaign->load('segment')) + [
            'variants' => $campaign->variants->map(fn (MarketingVariant $v): array => $this->variant($v))->values()->all(),
        ], status: 201);
    }

    public function update(Request $request, string $campaign): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        $found = $this->find($campaign);

        /*
         * A launched campaign (waiting for its time, or paused) was approved
         * by someone allowed to message many people. Changing its words or
         * its audience is approving it again (security review): without
         * this, a person who may only prepare campaigns could rewrite one
         * that is about to go out, or point it at every customer.
         */
        if ($found->getAttribute('status') !== 'draft') {
            $this->requirePermission($request, Permission::AdminBroadcastSend);
        }

        $model = $this->campaigns->update($found, $request->validate(self::campaignRules()), $request->user(),
            $request->user()->hasPermissionTo(Permission::AdminBroadcastSend->value));

        return ApiResponse::data($this->campaign($model->load('segment')) + [
            'variants' => $model->variants->map(fn (MarketingVariant $v): array => $this->variant($v))->values()->all(),
        ]);
    }

    public function act(Request $request, string $campaign, string $action): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        if (in_array($action, ['launch', 'resume'], true)) {
            $this->requirePermission($request, Permission::AdminBroadcastSend);
        }

        $model = $this->find($campaign);
        /** @var User $actor */
        $actor = $request->user();

        $model = match ($action) {
            'launch' => $this->campaigns->launch($model, $actor),
            'pause' => $this->campaigns->pause($model, $actor),
            'resume' => $this->campaigns->resume($model, $actor),
            'cancel' => $this->campaigns->cancel($model, $actor),
            default => throw DomainException::of(ErrorCode::NotFound),
        };

        // A "send now" may have finished by the time it returns (a synchronous queue).
        return ApiResponse::data($this->campaign($model->refresh()->load('segment')));
    }

    /** Send it now to the staff accounts on the test list (all, or the ones chosen). */
    public function test(Request $request, string $campaign): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        $validated = $request->validate(['recipient_ids' => ['nullable', 'array', 'max:'.(int) config('marketing.test_recipients_max', 10)], 'recipient_ids.*' => ['integer']]);
        $model = $this->find($campaign);

        $ids = DB::table('marketing_test_recipients')
            ->when(isset($validated['recipient_ids']), fn ($q) => $q->whereIn('id', $validated['recipient_ids']))
            ->orderBy('id')->limit((int) config('marketing.test_recipients_max', 10))
            ->pluck('user_id')->map(fn ($id): int => (int) $id)->values()->all();

        if ($ids === []) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['recipient_ids' => [__('Add a staff phone to the test list first.')]]);
        }

        return ApiResponse::data(['sent' => $this->campaigns->test($model, $ids, $request->user())]);
    }

    // --- Test list -------------------------------------------------------

    public function testRecipients(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);

        $rows = DB::table('marketing_test_recipients')->orderBy('id')->get();
        $names = User::query()->whereIn('id', $rows->pluck('user_id')->all())->pluck('name', 'id')->all();

        return ApiResponse::data($rows->map(fn ($row): array => [
            'id' => (int) $row->id,
            'name' => $names[(int) $row->user_id] ?? null,
            'added_at' => (string) $row->created_at,
        ])->values()->all());
    }

    /** A staff member's customer account, by its phone number. */
    // --- Ready-made campaigns ---------------------------------------------

    /**
     * The ready-made automatic campaigns (cart left, first order, gone
     * quiet, birthday, daily lunchtime offer), in English and French, and
     * the campaign made from each if it was added.
     */
    public function templates(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);

        return ApiResponse::data($this->templates->list());
    }

    /**
     * Add a ready-made campaign as a draft: off until someone launches it
     * from its page. Adding it twice returns the one already added.
     */
    public function addTemplate(Request $request, string $template): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        if (! array_key_exists($template, CampaignTemplates::all())) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        /** @var User $actor */
        $actor = $request->user();
        $added = $this->templates->add($template, $actor);

        return ApiResponse::data($this->campaign($added['campaign']->load('segment')) + [
            'variants' => $added['campaign']->variants()->get()->map(fn (MarketingVariant $v): array => $this->variant($v))->values()->all(),
        ], status: $added['created'] ? 201 : 200);
    }

    public function addTestRecipient(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);
        $validated = $request->validate(['phone' => ['required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/']]);

        $userId = $this->audience->userIdForPhone($validated['phone']);
        if ($userId === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['phone' => [__('No customer account has this phone number.')]]);
        }

        if (DB::table('marketing_test_recipients')->count() >= (int) config('marketing.test_recipients_max', 10)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['phone' => [__('The test list is full.')]]);
        }

        DB::table('marketing_test_recipients')->insertOrIgnore([
            'user_id' => $userId, 'added_by' => $request->user()?->getKey(), 'created_at' => now(),
        ]);
        $this->audit->record('marketing.test_recipient_added', actor: $request->user(), after: ['user_id' => $userId]);

        return ApiResponse::noContent();
    }

    public function removeTestRecipient(Request $request, int $recipient): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminMarketingManage);

        $userId = DB::table('marketing_test_recipients')->where('id', $recipient)->value('user_id');
        DB::table('marketing_test_recipients')->where('id', $recipient)->delete();
        if ($userId !== null) {
            $this->audit->record('marketing.test_recipient_removed', actor: $request->user(), after: ['user_id' => (int) $userId]);
        }

        return ApiResponse::noContent();
    }

    // --- Helpers ---------------------------------------------------------

    /** @return array<string, mixed> */
    private static function campaignRules(): array
    {
        return [
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'type' => ['required', 'string', 'in:'.implode(',', Campaigns::TYPES)],
            'trigger' => ['nullable', 'string', 'in:'.implode(',', Campaigns::TRIGGERS)],
            'trigger_delay' => ['nullable', 'integer', 'min:1', 'max:525600'],
            'segment_id' => ['nullable', 'uuid'],
            'channel_push' => ['nullable', 'boolean'],
            'channel_inbox' => ['nullable', 'boolean'],
            'channel_sms' => ['nullable', 'boolean'],
            // Shown in the notification and the inbox; must be HTTPS.
            'image_url' => ['nullable', 'string', 'max:500', 'url:https'],
            'deep_link_type' => ['nullable', 'string', 'in:restaurant,dish,offer,screen'],
            'deep_link_target' => ['nullable', 'string', 'max:120'],
            'send_at' => ['nullable', 'date'],
            'recurrence' => ['nullable', 'string', 'in:daily,weekly'],
            'recurrence_ends_at' => ['nullable', 'date', 'after:send_at'],
            'respect_quiet_hours' => ['nullable', 'boolean'],
            'quiet_start' => ['nullable', 'integer', 'min:0', 'max:1439'],
            'quiet_end' => ['nullable', 'integer', 'min:0', 'max:1439'],
            'frequency_cap' => ['nullable', 'integer', 'min:1', 'max:21'],
            'variants' => ['required', 'array', 'min:1', 'max:3'],
            'variants.*.code' => ['required', 'string', 'in:A,B,C'],
            'variants.*.split_percent' => ['required', 'integer', 'min:1', 'max:100'],
            // Short enough for a phone's notification banner.
            'variants.*.title_en' => ['required', 'string', 'min:3', 'max:80'],
            'variants.*.body_en' => ['required', 'string', 'min:3', 'max:240'],
            'variants.*.title_fr' => ['required', 'string', 'min:3', 'max:80'],
            'variants.*.body_fr' => ['required', 'string', 'min:3', 'max:240'],
            // Lingala, Swahili, Tshiluba: optional (French when empty).
            ...collect(Localized::rules(['title' => 80, 'body' => 240]))->mapWithKeys(fn (array $r, string $k): array => ["variants.*.{$k}" => $r])->all(),
        ];
    }

    private function find(string $publicId): MarketingCampaign
    {
        return MarketingCampaign::query()->where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function findSegment(string $publicId): MarketingSegment
    {
        return MarketingSegment::query()->where('public_id', $publicId)->whereNull('archived_at')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /** @return array<string, mixed> */
    private function segment(MarketingSegment $segment): array
    {
        return [
            'id' => $segment->getAttribute('public_id'),
            'name' => $segment->getAttribute('name'),
            'rules' => (object) $segment->rules,
            'updated_at' => $segment->getAttribute('updated_at')?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function campaign(MarketingCampaign $c): array
    {
        $segment = $c->getRelationValue('segment');

        return [
            'id' => $c->getAttribute('public_id'),
            'name' => $c->getAttribute('name'),
            'type' => $c->getAttribute('type'),
            'trigger' => $c->getAttribute('trigger'),
            'trigger_delay' => $c->getAttribute('trigger_delay'),
            'status' => $c->getAttribute('status'),
            'segment' => $segment instanceof MarketingSegment ? ['id' => $segment->getAttribute('public_id'), 'name' => $segment->getAttribute('name')] : null,
            'channels' => [
                'push' => (bool) $c->getAttribute('channel_push'),
                'inbox' => (bool) $c->getAttribute('channel_inbox'),
                'sms' => (bool) $c->getAttribute('channel_sms'),
            ],
            'image_url' => $c->getAttribute('image_url'),
            'deep_link' => $c->getAttribute('deep_link_type') === null ? null : [
                'type' => $c->getAttribute('deep_link_type'),
                'target' => $c->getAttribute('deep_link_target'),
            ],
            'send_at' => $c->getAttribute('send_at')?->toIso8601String(),
            'recurrence' => $c->getAttribute('recurrence'),
            'recurrence_ends_at' => $c->getAttribute('recurrence_ends_at')?->toIso8601String(),
            'next_run_at' => $c->getAttribute('next_run_at')?->toIso8601String(),
            'respect_quiet_hours' => (bool) $c->getAttribute('respect_quiet_hours'),
            'quiet_start' => (int) $c->getAttribute('quiet_start'),
            'quiet_end' => (int) $c->getAttribute('quiet_end'),
            'frequency_cap' => (int) $c->getAttribute('frequency_cap'),
            'launched_at' => $c->getAttribute('launched_at')?->toIso8601String(),
            'created_at' => $c->getAttribute('created_at')?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function variant(MarketingVariant $v): array
    {
        return [
            'code' => $v->getAttribute('code'),
            'split_percent' => (int) $v->getAttribute('split_percent'),
            'title_en' => $v->getAttribute('title_en'),
            'body_en' => $v->getAttribute('body_en'),
            'title_fr' => $v->getAttribute('title_fr'),
            'body_fr' => $v->getAttribute('body_fr'),
            ...Localized::present($v, ['title', 'body']),
        ];
    }

    /**
     * Message counts per campaign and variant, test sends left out.
     *
     * @param  list<int>  $campaignIds
     * @return array<int, array<int, array<string, int>>>
     */
    private function counts(array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $rows = DB::table('marketing_messages')
            ->whereIn('campaign_id', $campaignIds)
            ->where('is_test', false)
            ->groupBy('campaign_id', 'variant_id')
            ->selectRaw(<<<'SQL'
                campaign_id, variant_id,
                count(*) as targeted,
                count(*) filter (where status = 'sent') as sent,
                count(*) filter (where status = 'deferred') as waiting,
                count(*) filter (where status = 'skipped' and skip_reason = 'capped') as capped,
                count(*) filter (where status = 'skipped' and skip_reason <> 'capped') as skipped,
                count(*) filter (where delivered_at is not null) as delivered,
                count(*) filter (where opened_at is not null) as opened
                SQL)
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->campaign_id][(int) $row->variant_id] = [
                'targeted' => (int) $row->targeted,
                'sent' => (int) $row->sent,
                'waiting' => (int) $row->waiting,
                'capped' => (int) $row->capped,
                'skipped' => (int) $row->skipped,
                'delivered' => (int) $row->delivered,
                'opened' => (int) $row->opened,
            ];
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, int>>  $perVariant
     * @return array<string, int>
     */
    private function sumCounts(array $perVariant): array
    {
        $sum = ['targeted' => 0, 'sent' => 0, 'waiting' => 0, 'capped' => 0, 'skipped' => 0, 'delivered' => 0, 'opened' => 0];
        foreach ($perVariant as $counts) {
            foreach ($counts as $key => $value) {
                $sum[$key] += $value;
            }
        }

        return $sum;
    }

    /**
     * @param  array<int, array{customers: int, orders: int, totals: array<string, int>}>  $orders
     * @return array{customers: int, orders: int, totals: array<string, int>}
     */
    private function sumOrders(array $orders): array
    {
        $sum = ['customers' => 0, 'orders' => 0, 'totals' => []];
        foreach ($orders as $o) {
            $sum['customers'] += $o['customers'];
            $sum['orders'] += $o['orders'];
            foreach ($o['totals'] as $currency => $total) {
                $sum['totals'][$currency] = ($sum['totals'][$currency] ?? 0) + $total;
            }
        }

        return $sum;
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array{customers: int, orders: int, totals: array<string, int>}|null  $orders
     * @return array<string, mixed>
     */
    private function results(array $counts, ?array $orders): array
    {
        $counts += ['targeted' => 0, 'sent' => 0, 'waiting' => 0, 'capped' => 0, 'skipped' => 0, 'delivered' => 0, 'opened' => 0];
        $orders ??= ['customers' => 0, 'orders' => 0, 'totals' => []];

        return $counts + [
            'ordered_24h' => $orders['customers'],
            'orders_24h' => $orders['orders'],
            'order_totals_24h' => (object) $orders['totals'],
        ];
    }
}

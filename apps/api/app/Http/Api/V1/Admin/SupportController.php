<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Support\SupportCases;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\HelpArticle;
use App\Models\SupportCase;
use App\Models\SupportCaseEvent;
use App\Models\SupportSlaTarget;
use App\Models\SupportTeam;
use App\Models\User;
use App\Support\Localized;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Support cases, teams, targets and help articles (audit G-129).
 */
final class SupportController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function cases(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'acknowledged', 'resolved', 'unresolved'])],
            'team' => ['nullable', 'string', 'max:40'],
            'breached' => ['nullable', 'boolean'],
            'mine' => ['nullable', 'boolean'],
        ]);

        // Only the administrator's cities (tracker B1).
        $cases = $this->inAdminCities(SupportCase::query(), 'city_id')
            ->when(($validated['status'] ?? null) === 'unresolved', fn ($q) => $q->where('status', '!=', 'resolved'))
            ->when(isset($validated['status']) && $validated['status'] !== 'unresolved', fn ($q) => $q->where('status', $validated['status']))
            ->when(isset($validated['team']), fn ($q) => $q->whereHas('team', fn ($t) => $t->where('code', $validated['team'])))
            ->when($request->boolean('breached'), fn ($q) => $q->where(fn ($b) => $b->whereNotNull('response_breached_at')->orWhereNotNull('resolution_breached_at')))
            ->when($request->boolean('mine'), fn ($q) => $q->where('assigned_to', $request->user()->getKey()))
            ->with(['team', 'assignee:id,name', 'order:id,public_id,reference', 'requester:id,name'])
            ->orderByRaw("case status when 'open' then 0 when 'acknowledged' then 1 else 2 end")
            ->orderBy('respond_by')
            ->paginate(50);
        $cases->setCollection($cases->getCollection()->map(fn (SupportCase $c): array => $this->case($c)));

        return ApiResponse::paginated($cases, meta: [
            'open_breached' => $this->inAdminCities(SupportCase::query(), 'city_id')->where('status', '!=', 'resolved')
                ->where(fn ($b) => $b->whereNotNull('response_breached_at')->orWhereNotNull('resolution_breached_at'))->count(),
        ]);
    }

    public function show(Request $request, string $case): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $model = $this->find($case);

        return ApiResponse::data($this->case($model) + [
            'events' => SupportCaseEvent::where('support_case_id', $model->getKey())->with('actor:id,name')->orderBy('occurred_at')->orderBy('id')->get()
                ->map(fn (SupportCaseEvent $e): array => [
                    'action' => $e->getAttribute('action'),
                    'actor' => $e->getRelationValue('actor')?->getAttribute('name'),
                    'note' => $e->getAttribute('note'),
                    'occurred_at' => $e->getAttribute('occurred_at')?->toIso8601String(),
                ])->values()->all(),
        ]);
    }

    public function act(Request $request, string $case, SupportCases $cases): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate([
            'action' => ['required', Rule::in(['assign', 'acknowledge', 'resolve', 'note', 'reply'])],
            'team' => ['nullable', 'string', 'max:40'],
            'assignee_id' => ['nullable', 'uuid'],
            'resolution_code' => ['required_if:action,resolve', 'nullable', Rule::in(['answered', 'fixed', 'duplicate', 'no_response', 'other'])],
            // A note stays with staff; a reply goes to the customer who asked (TL-011).
            'note' => ['required_if:action,note', 'required_if:action,reply', 'nullable', 'string', 'max:2000'],
        ]);

        $model = $this->find($case);
        $actor = $request->user();

        match ((string) $validated['action']) {
            'assign' => $cases->assign($model,
                isset($validated['team']) ? SupportTeam::where('code', $validated['team'])->first() : $model->getRelationValue('team'),
                isset($validated['assignee_id']) ? $this->admin($validated['assignee_id']) : null, $actor),
            'acknowledge' => $cases->acknowledge($model, $actor, $validated['note'] ?? null),
            'resolve' => $cases->resolve($model, $actor, (string) $validated['resolution_code'], $validated['note'] ?? null),
            'note' => $cases->note($model, $actor, (string) $validated['note']),
            'reply' => $cases->reply($model, $actor, (string) $validated['note']),
            default => null,
        };

        return $this->show($request, $case);
    }

    public function teams(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);

        return ApiResponse::data([
            'teams' => SupportTeam::with('members:id,public_id,name')->orderBy('name')->get()->map(fn (SupportTeam $t): array => [
                'id' => $t->getAttribute('public_id'),
                'code' => $t->getAttribute('code'),
                'name' => $t->getAttribute('name'),
                'active' => (bool) $t->getAttribute('active'),
                'members' => $t->getRelationValue('members')->map(fn (User $u): array => ['id' => $u->getAttribute('public_id'), 'name' => $u->getAttribute('name')])->values()->all(),
            ])->values()->all(),
            'targets' => SupportSlaTarget::orderBy('response_minutes')->get()->map(fn (SupportSlaTarget $s): array => [
                'priority' => $s->getAttribute('priority'),
                'response_minutes' => (int) $s->getAttribute('response_minutes'),
                'resolution_minutes' => (int) $s->getAttribute('resolution_minutes'),
            ])->values()->all(),
        ]);
    }

    public function storeTeam(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/', Rule::unique('support_teams', 'code')],
            'name' => ['required', 'string', 'max:80'],
        ]);
        $team = SupportTeam::create($validated + ['active' => true]);

        return ApiResponse::data(['id' => $team->getAttribute('public_id')] + $validated, status: 201);
    }

    public function setMembers(Request $request, string $team): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate(['members' => ['present', 'array', 'max:50'], 'members.*' => ['uuid']]);
        $model = SupportTeam::where('public_id', $team)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $ids = array_map(fn (string $id): int => (int) $this->admin($id)->getKey(), $validated['members']);
        $model->members()->sync(array_fill_keys($ids, ['created_at' => now()]));
        app(AuditLogger::class)->record('support.team_members_set', $model, $request->user(), null, null, ['members' => $validated['members']]);

        return $this->teams($request);
    }

    public function updateTargets(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate([
            'targets' => ['required', 'array', 'min:1', 'max:4'],
            'targets.*.priority' => ['required', Rule::in(SupportCases::PRIORITIES)],
            'targets.*.response_minutes' => ['required', 'integer', 'min:1', 'max:100000'],
            'targets.*.resolution_minutes' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);

        foreach ($validated['targets'] as $t) {
            if ($t['resolution_minutes'] < $t['response_minutes']) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['targets' => [__('Resolution cannot be due before the first response.')]]);
            }
            SupportSlaTarget::updateOrCreate(['priority' => $t['priority']], [
                'response_minutes' => $t['response_minutes'], 'resolution_minutes' => $t['resolution_minutes'],
            ]);
        }
        app(AuditLogger::class)->record('support.targets_updated', null, $request->user(), null, null, $validated);

        return $this->teams($request);
    }

    // --- Help articles --------------------------------------------------------

    public function articles(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);

        return ApiResponse::data(HelpArticle::orderBy('position')->orderBy('id')->get()->map(fn (HelpArticle $a): array => $this->article($a))->values()->all());
    }

    public function storeArticle(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate($this->articleRules(creating: true));
        $article = HelpArticle::create($validated + ['updated_by' => $request->user()->getKey()]);

        return ApiResponse::data($this->article($article), status: 201);
    }

    public function updateArticle(Request $request, string $article): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate($this->articleRules(creating: false));
        $model = HelpArticle::where('public_id', $article)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $model->forceFill($validated + ['updated_by' => $request->user()->getKey()])->save();

        return ApiResponse::data($this->article($model));
    }

    public function destroyArticle(Request $request, string $article): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        HelpArticle::where('public_id', $article)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound))->delete();

        return ApiResponse::noContent();
    }

    /** @return array<string, array<int, mixed>> */
    private function articleRules(bool $creating): array
    {
        $r = $creating ? 'required' : 'sometimes';

        return [
            'slug' => [$r, 'string', 'max:80', 'regex:/^[a-z0-9-]+$/', ...($creating ? [Rule::unique('help_articles', 'slug')] : [])],
            'category' => [$r, Rule::in(['orders', 'delivery', 'payments', 'account', 'rewards', 'other'])],
            'title_en' => [$r, 'string', 'max:160'],
            'title_fr' => [$r, 'string', 'max:160'],
            'body_en' => [$r, 'string', 'max:10000'],
            'body_fr' => [$r, 'string', 'max:10000'],
            ...Localized::rules(['title' => 160, 'body' => 10000]),
            'published' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ];
    }

    /** @return array<string, mixed> */
    private function article(HelpArticle $a): array
    {
        return [
            'id' => $a->getAttribute('public_id'),
            'slug' => $a->getAttribute('slug'),
            'category' => $a->getAttribute('category'),
            'title_en' => $a->getAttribute('title_en'),
            'title_fr' => $a->getAttribute('title_fr'),
            'body_en' => $a->getAttribute('body_en'),
            'body_fr' => $a->getAttribute('body_fr'),
            ...Localized::present($a, ['title', 'body']),
            'published' => (bool) $a->getAttribute('published'),
            'position' => (int) $a->getAttribute('position'),
            'updated_at' => $a->getAttribute('updated_at')?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function case(SupportCase $c): array
    {
        return [
            'id' => $c->getAttribute('public_id'),
            'reference' => $c->getAttribute('reference'),
            'source' => $c->getAttribute('source'),
            'topic_code' => $c->getAttribute('topic_code'),
            'message' => $c->getAttribute('message'),
            'priority' => $c->getAttribute('priority'),
            'status' => $c->getAttribute('status'),
            'team' => $c->getRelationValue('team')?->getAttribute('name'),
            'team_code' => $c->getRelationValue('team')?->getAttribute('code'),
            'assignee' => $c->getRelationValue('assignee')?->getAttribute('name'),
            'requester' => $c->getRelationValue('requester')?->getAttribute('name'),
            'order_id' => $c->getRelationValue('order')?->getAttribute('public_id'),
            'order_reference' => $c->getRelationValue('order')?->getAttribute('reference'),
            'opened_at' => $c->getAttribute('opened_at')?->toIso8601String(),
            'respond_by' => $c->getAttribute('respond_by')?->toIso8601String(),
            'resolve_by' => $c->getAttribute('resolve_by')?->toIso8601String(),
            'first_response_at' => $c->getAttribute('first_response_at')?->toIso8601String(),
            'resolved_at' => $c->getAttribute('resolved_at')?->toIso8601String(),
            'response_breached' => $c->getAttribute('response_breached_at') !== null,
            'resolution_breached' => $c->getAttribute('resolution_breached_at') !== null,
            'resolution_code' => $c->getAttribute('resolution_code'),
        ];
    }

    private function find(string $publicId): SupportCase
    {
        return $this->inAdminCities(SupportCase::query(), 'city_id')->where('public_id', $publicId)->with(['team', 'assignee:id,name', 'order:id,public_id,reference', 'requester:id,name'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function admin(string $publicId): User
    {
        $user = User::where('public_id', $publicId)->first();
        if ($user === null || ! $user->hasRole(Role::TastyLifeAdmin->value)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['assignee_id' => [__('Choose a TastyLife administrator.')]]);
        }

        return $user;
    }
}

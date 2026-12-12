<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Risk\Integrity\AppAttest;
use App\Application\Risk\Integrity\AppIntegrity;
use App\Application\Risk\Integrity\DeviceCheck;
use App\Application\Risk\Integrity\PlayIntegrity;
use App\Application\Risk\PromoLimits;
use App\Application\Risk\RiskBlocks;
use App\Application\Risk\RiskDecisions;
use App\Application\Risk\RiskRules;
use App\Application\Risk\VelocityRules;
use App\Application\Settings\PlatformSettings;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\RiskFlag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Trust and safety on the risk page (enterprise gaps B4): the rules editor
 * (velocity, promotion limits, app integrity, made-up driver positions), the
 * automatic decisions, and blocking a phone or number from a flag.
 *
 * Rules are stored with the other risk thresholds (platform_settings "risk"),
 * so every change is in the audit trail with what it was before.
 */
final class TrustSafetyController extends Controller
{
    use RequiresPermission;

    private const SECTIONS = ['velocity', 'promo_limits', 'app_integrity', 'mock_location'];

    public function __construct(
        private readonly RiskRules $risk,
        private readonly PlatformSettings $settings,
        private readonly RiskBlocks $blocks,
    ) {}

    public function rules(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRiskManage);

        return ApiResponse::data($this->present($this->risk->thresholds()));
    }

    public function updateRules(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRiskManage);

        $rules = [];
        foreach (VelocityRules::ACTIONS as $kind => $actions) {
            foreach (VelocityRules::SCOPES as $scope) {
                $prefix = "velocity.{$kind}.{$scope}";
                $rules[$prefix.'.enabled'] = ['sometimes', 'boolean'];
                $rules[$prefix.'.max'] = ['sometimes', 'integer', 'between:1,10000'];
                $rules[$prefix.'.window_minutes'] = ['sometimes', 'integer', 'between:1,129600'];
                $rules[$prefix.'.action'] = ['sometimes', Rule::in($actions)];
            }
        }
        foreach (array_diff(PromoLimits::KINDS, ['voucher']) as $kind) {
            $rules["promo_limits.{$kind}.enabled"] = ['sometimes', 'boolean'];
            foreach (['accounts_per_device', 'accounts_per_phone', 'accounts_per_payment'] as $limit) {
                $rules["promo_limits.{$kind}.{$limit}"] = ['sometimes', 'integer', 'between:0,100'];
            }
        }
        $rules += [
            'app_integrity.enabled' => ['sometimes', 'boolean'],
            'app_integrity.failed_action' => ['sometimes', Rule::in(RiskDecisions::ACTIONS)],
            'app_integrity.missing_action' => ['sometimes', Rule::in(RiskDecisions::ACTIONS)],
            'app_integrity.max_age_minutes' => ['sometimes', 'integer', 'between:1,1440'],
            'mock_location.enabled' => ['sometimes', 'boolean'],
            'mock_location.count' => ['sometimes', 'integer', 'between:1,1000'],
            'mock_location.window_minutes' => ['sometimes', 'integer', 'between:1,10080'],
        ];

        $validated = $request->validate($rules);
        $changes = self::typed(array_intersect_key($validated, array_flip(self::SECTIONS)), (array) config('risk'));

        $saved = $this->settings->put('risk', (array) config('risk'), $changes, $request->user());

        return ApiResponse::data($this->present($saved));
    }

    public function decisions(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRiskManage);

        $validated = $request->validate([
            'action' => ['nullable', Rule::in(RiskDecisions::ACTIONS)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = DB::table('risk_decisions')
            ->when(isset($validated['action']), fn ($q) => $q->where('action', $validated['action']))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $page->setCollection($page->getCollection()->map(fn ($row): array => [
            'id' => (string) $row->public_id,
            'checkpoint' => (string) $row->checkpoint,
            'rule' => (string) $row->rule,
            'action' => (string) $row->action,
            'outcome' => $row->outcome,
            'details' => json_decode((string) ($row->details ?? 'null'), true),
            'at' => Carbon::parse((string) $row->created_at)->toIso8601String(),
        ]));

        return ApiResponse::paginated($page);
    }

    public function blocks(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRiskManage);

        return ApiResponse::data($this->blocks->list(liveOnly: $request->boolean('live')));
    }

    /** Block the phone or the number behind a flag. */
    public function blockFromFlag(Request $request, string $flag): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRiskManage);

        $validated = $request->validate([
            'type' => ['required', Rule::in(RiskBlocks::TYPES)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            // Empty: until lifted.
            'days' => ['nullable', 'integer', 'between:1,365'],
        ]);

        $model = RiskFlag::query()->where('public_id', $flag)->with('customer')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $value = $validated['type'] === 'device'
            ? (($model->details ?? [])['install_id'] ?? null)
            : $model->customer?->getAttribute('phone');

        if (! is_string($value) || $value === '') {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'type' => [$validated['type'] === 'device' ? __('This flag does not name a phone.') : __('This flag has no customer number.')],
            ]);
        }

        $block = $this->blocks->block(
            $validated['type'], $value, $validated['reason'], $request->user(), (int) $model->id,
            isset($validated['days']) ? now()->addDays((int) $validated['days']) : null,
        );

        return ApiResponse::data($block, status: 201);
    }

    public function lift(Request $request, string $block): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRiskManage);

        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return ApiResponse::data($this->blocks->lift($block, $request->user(), $validated['note'] ?? null));
    }

    /**
     * @param  array<string, mixed>  $thresholds
     * @return array<string, mixed>
     */
    private function present(array $thresholds): array
    {
        $out = array_intersect_key($thresholds, array_flip(self::SECTIONS));
        unset($out['promo_limits']['voucher']);

        return $out + [
            /**
             * Which actions each velocity rule may take.
             *
             * @var array<string, list<string>>
             */
            'velocity_actions' => VelocityRules::ACTIONS,
            /**
             * Which integrity checks have their keys set (config/integrity.php).
             *
             * @var array{play_integrity: bool, app_attest: bool, device_check: bool}
             */
            'integrity_providers' => [
                'play_integrity' => app(PlayIntegrity::class)->configured(),
                'app_attest' => app(AppAttest::class)->configured(),
                'device_check' => app(DeviceCheck::class)->configured(),
            ],
            'integrity_configured' => app(AppIntegrity::class)->configuredAnywhere(),
        ];
    }

    /**
     * Typed as the defaults are, so "5" from a form is stored as 5.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private static function typed(array $values, array $defaults): array
    {
        $out = [];

        foreach ($values as $key => $value) {
            $default = $defaults[$key] ?? null;

            $out[$key] = match (true) {
                is_array($value) => self::typed($value, is_array($default) ? $default : []),
                is_bool($default) => (bool) $value,
                is_int($default) => (int) $value,
                default => $value,
            };
        }

        return $out;
    }
}

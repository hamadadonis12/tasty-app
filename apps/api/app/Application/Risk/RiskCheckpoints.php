<?php

declare(strict_types=1);

namespace App\Application\Risk;

use App\Application\Risk\Integrity\AppIntegrity;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Support\Security\BlindIndex;
use App\Support\Security\StepUpPasses;

/**
 * The trust and safety checks at each moment that matters (enterprise gaps
 * B4): checkout, sign-up, a request for a sign-in code, and sign-in.
 *
 * In order:
 *  1. a phone or number an administrator blocked is refused;
 *  2. the velocity rules (VelocityRules) for this moment;
 *  3. at sign-in and checkout, the phone's latest integrity verdict
 *     (Play Integrity / App Attest / DeviceCheck), where those are set up.
 *
 * The strongest action of the rules over their limit wins: block refuses
 * (RISK_BLOCKED); step_up refuses with STEP_UP_REQUIRED until the customer
 * types a code sent to their phone, then lets the retry through; hold lets
 * the order in and keeps it from drivers (RiskRules::orderPlaced); allow
 * only writes the decision down. Before an account exists (sign-up, code
 * requests, sign-in) only allow and block apply.
 *
 * Runs before checkout opens its transaction, so the record of a refusal is
 * kept (RiskDecisions).
 */
final class RiskCheckpoints
{
    // wallet_transfer: sending money from the wallet (docs/ops/wallet.md);
    // only the blocks apply there, the wallet keeps its own limits.
    public const CHECKPOINTS = ['checkout', 'signup', 'otp_request', 'sign_in', 'wallet_transfer'];

    public function __construct(
        private readonly RiskRules $rules,
        private readonly VelocityRules $velocity,
        private readonly RiskBlocks $blocks,
        private readonly RiskDecisions $decisions,
        private readonly AppIntegrity $integrity,
    ) {}

    /**
     * @param  string|null  $phone  the account's or the typed number, E.164
     * @return array{action: string, hits: list<array<string, mixed>>}
     */
    public function check(string $checkpoint, RiskContext $context, ?string $phone, ?int $userId, string $app = 'customer', ?int $customerId = null): array
    {
        $phoneHashes = $phone === null ? [] : BlindIndex::phoneCandidates($phone);
        $settings = $this->rules->thresholds();

        // 1. Blocked by an administrator.
        $blocked = $this->blocks->find($context->installId, $phoneHashes);
        if ($blocked !== null) {
            $this->decisions->record($checkpoint, 'block.'.$blocked['type'], 'block', ['label' => $blocked['label']], $userId, outcome: 'refused');

            throw DomainException::of(ErrorCode::RiskBlocked);
        }

        // 2. Velocity, and 3. integrity.
        $hits = $this->velocity->hits($checkpoint, (array) ($settings['velocity'] ?? []), $context, $phoneHashes);

        if (in_array($checkpoint, ['checkout', 'sign_in'], true)) {
            $integrity = $this->integrityHit((array) ($settings['app_integrity'] ?? []), $context, $app);
            if ($integrity !== null) {
                $hits[] = $integrity;
            }
        }

        if ($hits === []) {
            return ['action' => 'allow', 'hits' => []];
        }

        // Before an account and an order exist, only allow and block mean anything.
        if ($checkpoint !== 'checkout') {
            $hits = array_map(fn (array $hit): array => in_array($hit['action'], ['step_up', 'hold'], true) ? ['action' => 'allow'] + $hit : $hit, $hits);
        }

        $action = RiskDecisions::strongest(...array_column($hits, 'action'));
        $passed = $action === 'step_up' && $userId !== null && StepUpPasses::consume($userId, $context->stepUpToken);
        $device = $context->installId === null ? null : RiskContext::deviceLabel($context->installId);

        foreach ($hits as $hit) {
            $outcome = match ($hit['action']) {
                'block' => 'refused',
                'step_up' => $passed ? 'passed' : 'asked',
                'hold' => 'held',
                default => 'watched',
            };

            $this->decisions->record($checkpoint, $hit['rule'], $hit['action'], array_filter([
                'count' => $hit['count'] ?? null,
                'max' => $hit['max'] ?? null,
                'window_minutes' => $hit['window_minutes'] ?? null,
                'reasons' => $hit['reasons'] ?? null,
                'device' => $device,
            ], fn ($v) => $v !== null), $userId, outcome: $action === $hit['action'] || $hit['action'] === 'allow' ? $outcome : 'outranked');
        }

        if ($action === 'block') {
            if ($checkpoint === 'checkout' && $customerId !== null) {
                $this->rules->flagCustomer(self::flagRule($hits), $customerId, null, self::flagDetails($hits, 'block', $context));
            }

            throw DomainException::of(ErrorCode::RiskBlocked);
        }

        if ($action === 'step_up' && ! $passed) {
            throw DomainException::of(ErrorCode::StepUpRequired, ['rules' => array_column($hits, 'rule')]);
        }

        return ['action' => $passed ? 'allow' : $action, 'hits' => $hits];
    }

    /**
     * The phone's integrity, against the "app_integrity" settings: a hit
     * when the latest check failed, or when there is none and one is wanted.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>|null
     */
    private function integrityHit(array $settings, RiskContext $context, string $app): ?array
    {
        if (! ($settings['enabled'] ?? false)) {
            return null;
        }

        // A known platform without keys is not checked. An unknown one is,
        // as soon as any platform is set up: leaving the header out must not
        // be a way around the check.
        $wanted = $context->platform === null ? $this->integrity->configuredAnywhere() : $this->integrity->configuredFor($context->platform);
        if (! $wanted) {
            return null;
        }

        $latest = $context->installId === null ? null
            : $this->integrity->latest($context->installId, $app, max(1, (int) ($settings['max_age_minutes'] ?? 30)));

        if ($latest === null) {
            return ['rule' => 'app_integrity.missing', 'action' => (string) ($settings['missing_action'] ?? 'allow')];
        }

        if ($latest['verdict'] === 'failed') {
            return ['rule' => 'app_integrity.failed', 'action' => (string) ($settings['failed_action'] ?? 'hold'), 'reasons' => $latest['reasons']];
        }

        return null;
    }

    /** @param  list<array<string, mixed>>  $hits */
    public static function flagRule(array $hits): string
    {
        foreach ($hits as $hit) {
            if (str_starts_with((string) $hit['rule'], 'velocity.')) {
                return 'velocity';
            }
        }

        return 'app_integrity';
    }

    /**
     * What a flag raised by these rules says.
     *
     * @param  list<array<string, mixed>>  $hits
     * @return array<string, mixed>
     */
    public static function flagDetails(array $hits, string $action, RiskContext $context): array
    {
        return array_filter([
            'action' => $action,
            'rules' => array_map(fn (array $hit): array => array_filter([
                'rule' => $hit['rule'],
                'action' => $hit['action'],
                'count' => $hit['count'] ?? null,
                'max' => $hit['max'] ?? null,
                'window_minutes' => $hit['window_minutes'] ?? null,
                'reasons' => $hit['reasons'] ?? null,
            ], fn ($v) => $v !== null), $hits),
            // Lets the risk page block this phone from the flag.
            'install_id' => $context->installId,
        ], fn ($v) => $v !== null);
    }
}

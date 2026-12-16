<?php

declare(strict_types=1);

namespace App\Application\Risk;

/**
 * "Too many, too fast" rules (enterprise gaps B4).
 *
 * Each rule counts one kind of event from one phone (install id), one
 * network address or one phone number within a window of minutes, and has
 * an action for when the count reaches its limit (config/risk.php,
 * "velocity"; changed on the risk page). A rule is "at most `max` in
 * `window_minutes`": the next one over the limit takes the action.
 */
final class VelocityRules
{
    /** Rule kind => the event it counts. */
    public const KINDS = [
        'orders' => 'order_placed',
        'cancellations' => 'order_cancelled',
        'failed_payments' => 'payment_failed',
        'signups' => 'signup',
        'otp_requests' => 'otp_request',
    ];

    public const SCOPES = ['device', 'ip', 'phone'];

    /** Where each kind is checked. */
    public const CHECKPOINT_KINDS = [
        'checkout' => ['orders', 'cancellations', 'failed_payments'],
        'signup' => ['signups', 'otp_requests'],
        'otp_request' => ['otp_requests'],
        'sign_in' => [],
        'wallet_transfer' => [],
    ];

    /** The actions each kind may take: step_up and hold need an account and an order. */
    public const ACTIONS = [
        'orders' => ['allow', 'step_up', 'hold', 'block'],
        'cancellations' => ['allow', 'step_up', 'hold', 'block'],
        'failed_payments' => ['allow', 'step_up', 'hold', 'block'],
        'signups' => ['allow', 'block'],
        'otp_requests' => ['allow', 'block'],
    ];

    public function __construct(private readonly RiskEvents $events) {}

    /**
     * The rules over their limit at this checkpoint.
     *
     * @param  array<string, mixed>  $settings  the "velocity" settings
     * @param  list<string>  $phoneHashes
     * @return list<array{rule: string, action: string, count: int, max: int, window_minutes: int}>
     */
    public function hits(string $checkpoint, array $settings, RiskContext $context, array $phoneHashes): array
    {
        $values = [
            'device' => $context->installId === null ? [] : [$context->installId],
            'ip' => $context->ipHashes(),
            'phone' => $phoneHashes,
        ];

        $hits = [];

        foreach (self::CHECKPOINT_KINDS[$checkpoint] ?? [] as $kind) {
            foreach (self::SCOPES as $scope) {
                $rule = $settings[$kind][$scope] ?? null;

                if (! is_array($rule) || ! ($rule['enabled'] ?? false) || $values[$scope] === []) {
                    continue;
                }

                $max = max(1, (int) $rule['max']);
                $window = max(1, (int) $rule['window_minutes']);
                $count = $this->events->count(self::KINDS[$kind], $scope, $values[$scope], $window);

                if ($count >= $max) {
                    $action = (string) $rule['action'];

                    $hits[] = [
                        'rule' => "velocity.{$kind}.{$scope}",
                        'action' => in_array($action, self::ACTIONS[$kind], true) ? $action : 'allow',
                        'count' => $count,
                        'max' => $max,
                        'window_minutes' => $window,
                    ];
                }
            }
        }

        return $hits;
    }
}

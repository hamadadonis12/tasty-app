<?php

declare(strict_types=1);

namespace App\Application\Wallet;

use App\Application\Settings\PlatformSettings;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The wallet's switches and limits (config/wallet.php, changed on the admin
 * console's Wallet settings page).
 *
 * Every switch starts off: holding customers' money and letting them send it
 * to each other needs an e-money licence or a licensed partner in the DRC
 * (docs/ops/wallet.md).
 */
final class WalletSettings
{
    public const KEY = 'wallet';

    public function __construct(private readonly PlatformSettings $settings) {}

    /** @return array<string, mixed> */
    public function all(): array
    {
        $all = $this->settings->get(self::KEY, $this->defaults());
        unset($all['card_gateway'], $all['card_simulated_secret']);

        return $all;
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        $defaults = (array) config('wallet');
        unset($defaults['card_gateway'], $defaults['card_simulated_secret']);

        return $defaults;
    }

    public function enabled(): bool
    {
        return (bool) $this->all()['enabled'];
    }

    public function topUpsEnabled(): bool
    {
        $all = $this->all();

        return (bool) $all['enabled'] && (bool) $all['topups_enabled'];
    }

    public function transfersEnabled(): bool
    {
        $all = $this->all();

        return (bool) $all['enabled'] && (bool) $all['transfers_enabled'];
    }

    public function payWithWalletEnabled(): bool
    {
        $all = $this->all();

        return (bool) $all['enabled'] && (bool) $all['pay_with_wallet_enabled'];
    }

    public function currency(): string
    {
        return (string) $this->all()['currency'];
    }

    public function limit(string $path): int
    {
        return (int) data_get($this->all(), $path, 0);
    }

    /** Refused with WALLET_UNAVAILABLE when the switch is off. */
    public function require(string $what): void
    {
        $on = match ($what) {
            'wallet' => $this->enabled(),
            'topups' => $this->topUpsEnabled(),
            'transfers' => $this->transfersEnabled(),
            'pay' => $this->payWithWalletEnabled(),
            default => false,
        };

        if (! $on) {
            throw DomainException::of(ErrorCode::WalletUnavailable, ['feature' => $what]);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        $amount = ['sometimes', 'integer', 'min:0', 'max:100000000000'];

        return [
            'enabled' => ['sometimes', 'boolean'],
            'topups_enabled' => ['sometimes', 'boolean'],
            'transfers_enabled' => ['sometimes', 'boolean'],
            'pay_with_wallet_enabled' => ['sometimes', 'boolean'],
            'currency' => ['sometimes', 'string', Rule::in(Currency::codes())],
            'max_balance_centimes' => $amount,
            'topup' => ['sometimes', 'array:min_centimes,max_centimes,daily_max_centimes'],
            'topup.min_centimes' => $amount,
            'topup.max_centimes' => $amount,
            'topup.daily_max_centimes' => $amount,
            'transfer' => ['sometimes', 'array:min_centimes,max_centimes,daily_max_centimes,monthly_max_centimes,daily_count,daily_recipients,hourly_count,min_account_age_days,review_above_centimes,confirm_minutes,confirm_attempts'],
            'transfer.min_centimes' => $amount,
            'transfer.max_centimes' => $amount,
            'transfer.daily_max_centimes' => $amount,
            'transfer.monthly_max_centimes' => $amount,
            'transfer.daily_count' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'transfer.daily_recipients' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'transfer.hourly_count' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'transfer.min_account_age_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'transfer.review_above_centimes' => $amount,
            'transfer.confirm_minutes' => ['sometimes', 'integer', 'min:2', 'max:30'],
            'transfer.confirm_attempts' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'adjustment_max_centimes' => $amount,
        ];
    }

    /**
     * Save changes from the console, on the audit trail.
     *
     * The currency may only change while nobody holds money: balances are
     * never converted.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function update(array $changes, User $actor, bool $moneyHeld): array
    {
        $validated = Validator::make($changes, self::rules())->validate();
        $current = $this->all();

        if (isset($validated['currency']) && $validated['currency'] !== $current['currency'] && $moneyHeld) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'currency' => [__('The wallet currency cannot change while customers hold money in their wallets.')],
            ]);
        }

        $after = array_replace_recursive($current, $validated);

        foreach (['topup', 'transfer'] as $group) {
            if ((int) $after[$group]['min_centimes'] > (int) $after[$group]['max_centimes']) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    $group.'.min_centimes' => [__('The smallest amount cannot be more than the largest.')],
                ]);
            }
        }

        $this->settings->put(self::KEY, $this->defaults(), $validated, $actor);

        return $this->all();
    }
}

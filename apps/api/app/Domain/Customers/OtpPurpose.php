<?php

declare(strict_types=1);

namespace App\Domain\Customers;

/**
 * What a code is for.
 *
 * Codes are scoped to a purpose so one issued to sign in cannot be used to
 * complete a registration. Without this, an attacker who could read a login
 * code for a number they control could use it to finish a signup they started
 * for someone else's details.
 */
enum OtpPurpose: string
{
    case Login = 'login';
    case Signup = 'signup';

    /** A driver applying to deliver. Separate so a customer code cannot finish it. */
    case DriverSignup = 'driver_signup';

    /** Confirms that the person deleting an account holds its phone (audit NF-018). */
    case AccountDeletion = 'account_delete';

    /** A driver setting a new password (audit NF-106). */
    case DriverPasswordReset = 'driver_password';

    /** Confirms it is the customer before a checkout a risk rule questioned (enterprise gaps B4). */
    case StepUp = 'step_up';

    /** Confirms a customer is sending money from their wallet (docs/ops/wallet.md). */
    case WalletTransfer = 'wallet_transfer';

    public function smsTemplate(): string
    {
        return match ($this) {
            self::Login => __('Your TastyLife sign-in code is %s. It expires in %d minutes.'),
            self::Signup, self::DriverSignup => __('Your TastyLife verification code is %s. It expires in %d minutes.'),
            self::DriverPasswordReset => __('Your TastyLife code to set a new password is %s. It expires in %d minutes.'),
            self::StepUp => __('Your TastyLife code to confirm it is you is %s. It expires in %d minutes. If you did not ask for this, ignore it.'),
            self::WalletTransfer => __('Your TastyLife code to confirm sending money is %s. It expires in %d minutes. Never give this code to anyone, even someone who says they work for TastyLife.'),
            self::AccountDeletion => __('Your code to delete your TastyLife account is %s. It expires in %d minutes. If you did not ask for this, ignore it.'),
        };
    }
}

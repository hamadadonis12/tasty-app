<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Audit\AuditLogger;
use App\Application\Privacy\Consents;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\Order;
use App\Models\OtpCode;
use App\Models\PendingRegistration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * A customer deleting their own account.
 *
 * Everything that identifies them goes: name, phone, email, saved addresses,
 * sign-in codes, push registrations and every session. What stays is the
 * record that orders happened - restaurants and drivers were paid for them,
 * and the accounts must still add up - attached to a customer row that no
 * longer says who it was.
 *
 * The account cannot be used again: its sessions are revoked, its password is
 * one nobody knows, and it is suspended so a token minted in a race is
 * refused on its next request. It is marked deleted (account_deleted_at), so
 * support sees "Deleted" rather than "Suspended" and cannot reinstate it. The phone number and email are free for a new
 * account straight away.
 *
 * Refused while an order is on its way: the driver needs the address and the
 * customer needs the handover code until it arrives.
 */
final class AccountDeletion
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function delete(Customer $customer, User $user): void
    {
        DB::transaction(function () use ($customer, $user): void {
            $customer = Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();

            $inFlight = Order::where('customer_id', $customer->id)
                ->whereNotIn('status', ['delivered', 'cancelled'])
                ->exists();

            if ($inFlight) {
                throw DomainException::of(
                    ErrorCode::OrderAlreadyActive,
                    message: __('Your account can be deleted once your current order has been delivered or cancelled.'),
                );
            }

            $phones = array_filter([$customer->phone, $user->phone]);

            // Orders keep their rows; customer_address_id is set to null.
            $customer->addresses()->delete();

            /*
             * Past orders keep only the part of town (audit NF-048).
             *
             * Each order held a full copy of the address, directions and GPS
             * point, so a "deleted" customer could still be found from the
             * order records. Receipts and restaurant reports need the order,
             * not where the person lives: the commune stays, the rest goes.
             */
            Order::where('customer_id', $customer->id)
                ->whereNotNull('address_snapshot')
                ->get(['id', 'address_snapshot'])
                ->each(function (Order $order): void {
                    $snapshot = is_array($order->address_snapshot) ? $order->address_snapshot : [];

                    Order::whereKey($order->id)->update([
                        'address_snapshot' => json_encode(['commune' => $snapshot['commune'] ?? null]),
                    ]);
                });

            $customer->forceFill([
                'name' => 'Deleted customer',
                'first_name' => null,
                'last_name' => null,
                'email' => null,
                'phone' => null,
                'phone_verified_at' => null,
                'default_address_id' => null,
                // What they eat or avoid goes too (TL-005).
                'dietary_preferences' => [],
                'avoid_allergens' => [],
            ])->save();

            OtpCode::wherePhone(array_values($phones))->delete();
            PendingRegistration::wherePhone(array_values($phones))->delete();
            DeviceToken::where('user_id', $user->id)->delete();
            // Their privacy choices go too (close-out A6).
            app(Consents::class)->erase($user);
            $user->tokens()->delete();

            $user->forceFill([
                'name' => 'Deleted customer',
                'email' => 'deleted-'.$user->public_id.'@deleted.invalid',
                'phone' => null,
                'password' => Hash::make(Str::random(64)),
                'remember_token' => null,
            ])->save();

            $user->suspend('Account deleted by the customer');
            // Marked as deleted, not just suspended, so support cannot
            // reinstate it or give it anything (PR #60 review, NF-166).
            $user->forceFill(['account_deleted_at' => now()])->save();

            // Who and when, never what was removed: the trail must not become
            // the copy of the personal data the deletion was meant to erase.
            $this->audit->record('customer.account_deleted', $customer, $user);
        });
    }
}

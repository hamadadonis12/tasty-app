<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Accounts\OtpService;
use App\Application\Accounts\SignInSessions;
use App\Application\Audit\AuditLogger;
use App\Application\Customers\AccountDeletion;
use App\Application\Customers\CustomerAuthService;
use App\Application\Customers\LoyaltyLedger;
use App\Application\Devices\DeviceRegistry;
use App\Application\Privacy\Consents;
use App\Application\Privacy\PersonalData;
use App\Domain\Customers\OtpPurpose;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\CustomerResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Api\V1\Support\CurrentCredential;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\Referral;
use App\Models\ReferralCode;
use App\Models\User;
use App\Support\Security\KnownSignIns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

final class AuthController extends Controller
{
    use ResolvesCustomer;

    public function __construct(
        private readonly CustomerAuthService $auth,
        private readonly DeviceRegistry $devices,
    ) {}

    /** Every sign-up and sign-in records the phone it came from. */
    private function recordDevice(Request $request, Customer $customer, bool $atSignup = false): void
    {
        $user = $customer->getRelationValue('user') ?? $customer->user()->first();

        if ($user instanceof User) {
            $this->devices->recordFromRequest($request, $user, 'customer', $atSignup);
        }
    }

    /** The signed-in devices list, and a notice for a new phone (B4). */
    private function recordSession(Request $request, Customer $customer, string $token): void
    {
        $user = $customer->getRelationValue('user') ?? $customer->user()->first();

        if ($user instanceof User) {
            app(SignInSessions::class)->signedIn($user, 'customer', $token, $request);
        }
    }

    public function requestLoginCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            // Optional: the phone asking, by its install id and system. One
            // that signed in with this number before still gets a code when
            // strangers have used up the number's allowance.
            ...DeviceRegistry::rules(),
        ]);

        return ApiResponse::data(
            $this->auth->requestLoginCode($validated['phone'], $request->ip(), KnownSignIns::deviceOf($request))
        );
    }

    public function verifyLoginCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            'code' => ['required', 'string', 'max:12'],
            'device_name' => ['required', 'string', 'max:120'],
            // The phone signing in: install id, system, push token (optional).
            ...DeviceRegistry::rules(),
        ]);

        $result = $this->auth->verifyLoginCode(
            $validated['phone'],
            $validated['code'],
            $validated['device_name'],
        );

        $this->recordDevice($request, $result['customer']);
        $this->recordSession($request, $result['customer'], $result['token']);

        return ApiResponse::data([
            'customer' => CustomerResource::make($result['customer']),
            'token' => $result['token'],
        ]);
    }

    public function beginSignup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['required', 'string', 'max:24'],

            // The address is optional at this point: a customer may register
            // from checkout with a temporary location they have not saved.
            'address' => ['nullable', 'array'],
            'address.label' => ['nullable', Rule::in(['Home', 'Work', 'Other'])],
            'address.address' => ['required_with:address', 'string', 'max:255'],
            'address.commune' => ['nullable', 'string', 'max:120'],
            'address.neighbourhood' => ['nullable', 'string', 'max:120'],
            'address.building' => ['nullable', 'string', 'max:120'],
            'address.unit' => ['nullable', 'string', 'max:60'],
            'address.floor' => ['nullable', 'string', 'max:30'],
            'address.landmark' => ['nullable', 'string', 'max:255'],
            'address.instructions' => ['nullable', 'string', 'max:500'],
            // Coordinates are required with an address: text alone cannot
            // decide coverage, dispatch or tracking.
            'address.lat' => ['required_with:address', 'numeric', 'between:-90,90'],
            'address.lng' => ['required_with:address', 'numeric', 'between:-180,180'],

            // Which terms and privacy policy were accepted (audit G-116).
            'terms_version' => ['nullable', 'string', 'max:20'],

            // Where they heard of TastyLife, if they answered (optional).
            'heard_from' => ['nullable', Rule::in(Customer::HEARD_FROM)],
        ]);

        return ApiResponse::data(
            $this->auth->beginSignup($validated, $request->ip()),
            status: 201,
        );
    }

    public function verifySignup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:24'],
            'code' => ['required', 'string', 'max:12'],
            'device_name' => ['required', 'string', 'max:120'],
            // Returned by the sign-up request. Ties the code to the details
            // this person typed, so a stranger restarting the sign-up for
            // the same number cannot have it create *their* account (G-168).
            'registration_id' => ['required', 'uuid'],
            // The phone signing up: install id, system, push token (optional).
            ...DeviceRegistry::rules(),
        ]);

        $result = $this->auth->verifySignup(
            $validated['phone'],
            $validated['code'],
            $validated['device_name'],
            $validated['registration_id'],
        );

        $this->recordDevice($request, $result['customer'], atSignup: true);
        $this->recordSession($request, $result['customer'], $result['token']);

        return ApiResponse::data([
            'customer' => CustomerResource::make($result['customer']),
            'token' => $result['token'],
            'address' => $result['address'] === null
                ? null
                : CustomerResource::address($result['address']),
        ], status: 201);
    }

    /**
     * The call the app makes on launch to restore a session.
     */
    public function me(Request $request): JsonResponse
    {
        $customer = $this->customer($request);

        return ApiResponse::data([
            'customer' => CustomerResource::make(
                $customer->load('defaultAddress'),
                app(LoyaltyLedger::class)->balanceFor($customer),
            ),
            'addresses' => $customer->addresses()->orderByDesc('is_default')->get()
                ->map(fn ($a) => CustomerResource::address($a))->values()->all(),
        ]);
    }

    /**
     * Change name and email (audit CA-28). The phone number is the sign-in,
     * so it changes only through support, never by a form.
     */
    public function update(Request $request): JsonResponse
    {
        $customer = $this->customer($request);

        $request->merge(array_filter([
            'email' => $request->has('email') && $request->input('email') !== null
                ? mb_strtolower(trim((string) $request->input('email'))) : null,
        ], fn ($v) => $v !== null));

        $validated = $request->validate([
            'first_name' => ['sometimes', 'string', 'min:1', 'max:80'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            // Not unique (review L8): "already taken" told any customer
            // whether an address belonged to someone else. It is contact
            // details only; nobody signs in or is found by it.
            'email' => ['sometimes', 'nullable', 'email', 'max:190'],
        ]);

        $before = $customer->only(array_keys($validated));
        $customer->forceFill($validated);
        $customer->forceFill(['name' => trim($customer->getAttribute('first_name').' '.$customer->getAttribute('last_name'))])->save();

        // The login account's display name follows; its email never does.
        $customer->user?->forceFill(['name' => $customer->name])->save();

        app(AuditLogger::class)->record('customer.profile_updated', $customer, $request->user(),
            before: $before, after: $customer->only(array_keys($validated)));

        return $this->me($request);
    }

    public function logout(Request $request): JsonResponse
    {
        // Only this device's token. Signing out on a phone should not sign the
        // customer out of a tablet they left at home.
        CurrentCredential::revoke($request);

        return ApiResponse::noContent();
    }

    /**
     * Stay signed in: swap this phone's token for a new one.
     *
     * The app calls this every few days while it is used. The new token lasts
     * thirty days from now; the old one keeps working for five minutes, so a
     * reply lost on a bad connection does not sign the customer out. Only a
     * token can be refreshed - a browser session cookie is refused.
     */
    public function refresh(Request $request): JsonResponse
    {
        $this->customer($request);

        $user = $request->user();
        $token = $user?->currentAccessToken();

        if (! $user instanceof User || ! $token instanceof PersonalAccessToken) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('Only an app sign-in can be refreshed.'));
        }

        $issued = $this->auth->refreshToken($user, $token);

        return ApiResponse::data([
            'token' => $issued['token'],
            /**
             * When the new token ends (ISO 8601), or null if tokens never do.
             *
             * @var string|null
             */
            'expires_at' => $issued['expires_at'],
        ]);
    }

    /**
     * Delete my account.
     *
     * Asks for `confirm: true` so a stray request cannot do it; the app puts
     * that behind its own confirmation. Refused with ORDER_ALREADY_ACTIVE
     * while an order is on its way.
     */
    /**
     * Everything TastyLife holds about this customer, for them to keep
     * (audit G-128). Their own data only; nothing about drivers or kitchens.
     */
    public function export(Request $request): JsonResponse
    {
        $customer = $this->customer($request);

        $orders = $customer->orders()->with(['items', 'branch.restaurant'])->orderByDesc('id')->get();
        $loyalty = LoyaltyEntry::where('customer_id', $customer->id)->orderBy('id')->get();
        $user = $request->user();
        $token = $user?->currentAccessToken();
        // The inbox, push devices, help requests and ratings, each from the
        // module that keeps them (Privacy\PersonalData).
        $kept = app(PersonalData::class)->export((int) $customer->getAttribute('user_id'), (int) $customer->getKey());

        app(AuditLogger::class)->record('customer.data_exported', subject: $customer, actor: $request->user());

        return ApiResponse::data([
            'exported_at' => now()->toIso8601String(),
            'profile' => CustomerResource::make($customer),
            'addresses' => $customer->addresses()->get()->map(fn ($a): array => [
                'label' => $a->getAttribute('label'),
                'address' => $a->getAttribute('address'),
                'instructions' => $a->getAttribute('instructions'),
                'lat' => (float) $a->getAttribute('lat'),
                'lng' => (float) $a->getAttribute('lng'),
            ])->values()->all(),
            'orders' => $orders->map(fn ($o): array => [
                'reference' => $o->getAttribute('reference'),
                'status' => $o->getAttribute('status')?->value,
                'restaurant' => $o->getRelationValue('branch')?->getRelationValue('restaurant')?->getAttribute('name'),
                'placed_at' => $o->getAttribute('created_at')?->toIso8601String(),
                'total_centimes' => $o->getAttribute('total_centimes'),
                // The driver's tip and what the customer paid in all, as the
                // order page shows it (QA Q3): 24 585 FC of food and fees and
                // a 1 000 FC tip is 25 585 FC paid.
                'tip_centimes' => (int) ($o->getAttribute('tip_centimes') ?? 0),
                // A checkout tip is paid with the order (OrderTips::amountDue;
                // Customers may not call Ordering, so the same rule here).
                'amount_due_centimes' => (int) $o->getAttribute('total_centimes')
                    + ($o->getAttribute('tip_source') === 'checkout' ? (int) ($o->getAttribute('tip_centimes') ?? 0) : 0),
                'currency' => $o->getAttribute('currency') ?? 'CDF',
                'items' => $o->getRelationValue('items')->map(fn ($i): array => [
                    'name' => $i->getAttribute('name'),
                    'quantity' => $i->getAttribute('quantity'),
                    'line_total_centimes' => $i->getAttribute('line_total_centimes'),
                ])->values()->all(),
            ])->values()->all(),
            // What they told us they eat, or do not (TL-005).
            'dietary_preferences' => [
                'dietary' => DietaryPreferenceController::codes($customer->getAttribute('dietary_preferences')),
                'allergens' => DietaryPreferenceController::codes($customer->getAttribute('avoid_allergens')),
            ],
            /**
             * Every privacy choice they made, and when (close-out A6).
             *
             * @var list<array{purpose: string, given: bool, version: string, source: string, as: string, at: string|null}>
             */
            'consents' => app(Consents::class)->history($request->user()),
            'loyalty' => $loyalty->map(fn ($e): array => [
                'reason' => $e->getAttribute('reason'),
                'points' => (int) $e->getAttribute('points'),
                'at' => Carbon::parse((string) $e->getAttribute('occurred_at'))->toIso8601String(),
            ])->values()->all(),
            /*
             * The rest of what is kept (staging QA Q2): the screen says
             * "Everything TastyLife keeps", so everything is here.
             */
            // Which notifications they asked for.
            'notification_settings' => [
                'order_updates' => (bool) $customer->getAttribute('notify_order_updates'),
                'offers' => (bool) $customer->getAttribute('notify_offers'),
            ],
            // The phones signed in to the account now.
            'signed_in_devices' => $user instanceof User
                ? array_map(fn (array $d): array => [
                    'name' => $d['name'],
                    'platform' => $d['platform'],
                    'signed_in_at' => $d['signed_in_at'],
                    'last_used_at' => $d['last_used_at'],
                    'current' => $d['current'],
                ], app(SignInSessions::class)->list($user, $token instanceof PersonalAccessToken ? (int) $token->getKey() : null))
                : [],
            'favourites' => $customer->favouriteRestaurants()->orderByDesc('customer_favourites.id')->pluck('name')->map(fn ($n): string => (string) $n)->values()->all(),
            'referral' => [
                'code' => ReferralCode::where('customer_id', $customer->id)->value('code'),
                'friends_invited' => Referral::where('referrer_customer_id', $customer->id)->count(),
            ],
            /** @var list<array{type: string, title: string, body: string, read: bool, at: string}> */
            'notifications' => $kept['notifications'] ?? [],
            /** @var list<array{platform: string, app: string, language: string, added_at: string|null, last_seen_at: string|null, removed_at: string|null}> */
            'push_devices' => $kept['push_devices'] ?? [],
            /** @var list<array{reference: string, topic: string, message: string|null, status: string, opened_at: string}> */
            'support_cases' => $kept['support_cases'] ?? [],
            /** @var list<array{restaurant: string|null, restaurant_score: int, driver_score: int|null, comment: string|null, at: string|null}> */
            'ratings' => $kept['ratings'] ?? [],
        ]);
    }

    /**
     * Send a code to the account's phone before deleting it (audit NF-018).
     *
     * A sign-in token and confirm=true used to be enough, so an unlocked
     * phone or a leaked token could erase an account for good.
     */
    public function deletionCode(Request $request, OtpService $otp): JsonResponse
    {
        $customer = $this->customer($request);
        $issued = $otp->issue(PhoneNumber::parse((string) $customer->getAttribute('phone')), OtpPurpose::AccountDeletion, ip: $request->ip());

        return ApiResponse::data([
            'sent' => $issued['sent'],
            'expires_at' => $issued['expires_at'],
            'resend_after' => $issued['resend_after'],
            // Shown only where codes are simulated (local and demo builds).
            'code' => $issued['code'],
        ], status: 202);
    }

    public function destroy(Request $request, AccountDeletion $deletion, OtpService $otp): JsonResponse
    {
        $validated = $request->validate([
            'confirm' => ['required', 'accepted'],
            'code' => ['required', 'string', 'max:10'],
        ]);

        $customer = $this->customer($request);
        $otp->verify(PhoneNumber::parse((string) $customer->getAttribute('phone')), OtpPurpose::AccountDeletion, $validated['code']);

        $deletion->delete($customer, $request->user());

        return ApiResponse::noContent();
    }
}

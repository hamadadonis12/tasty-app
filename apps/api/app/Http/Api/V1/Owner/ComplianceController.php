<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Restaurants\RestaurantContracts;
use App\Application\Restaurants\RestaurantKyc;
use App\Application\Restaurants\RestaurantPayoutAccounts;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The owner's Compliance page (close-out A5): the restaurant's papers, the
 * contract to accept and where it is paid.
 *
 * Only the restaurant's owner - not its staff - sees or changes any of it:
 * identity papers and bank details are not a kitchen's business. Payout
 * numbers are only ever returned masked.
 */
final class ComplianceController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly RestaurantKyc $kyc,
        private readonly RestaurantContracts $contracts,
        private readonly RestaurantPayoutAccounts $payouts,
    ) {}

    /** Where the restaurant stands: documents, contract, payout account, and whether it may go live. */
    public function show(Request $request, string $restaurant): JsonResponse
    {
        return ApiResponse::data($this->kyc->overview($this->ownedRestaurant($request, $restaurant)));
    }

    /**
     * Send one paper: a photo (JPEG, PNG) or a PDF, up to 5 MB. Replaces one
     * of the same type still waiting for review.
     */
    public function upload(Request $request, string $restaurant): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(RestaurantKyc::TYPES)],
            // 5 MB: the portal sends it through a server action capped at 6 MB.
            'file' => ['required', 'file', 'mimetypes:image/jpeg,image/png,application/pdf', 'max:5120'],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after:today'],
            'reference' => ['nullable', 'string', 'max:80'],
        ]);

        $model = $this->ownedRestaurant($request, $restaurant);
        $document = $this->kyc->upload($model, $this->user($request), $validated['type'], $validated['file'],
            $validated['expires_on'] ?? null, $validated['reference'] ?? null);

        return ApiResponse::data(RestaurantKyc::present($document), status: 201);
    }

    /** Accept the contract version shown. Who, when and from which address are kept. */
    public function acceptContract(Request $request, string $restaurant): JsonResponse
    {
        $validated = $request->validate(['version' => ['required', 'string', 'max:40']]);

        $model = $this->ownedRestaurant($request, $restaurant);
        $this->contracts->accept($model, $this->user($request), $validated['version'], $request->ip(), $request->userAgent());

        return ApiResponse::data($this->kyc->overview($model));
    }

    /** A new payout account: checked by TastyLife, used 24 hours later at the earliest. */
    public function storePayoutAccount(Request $request, string $restaurant): JsonResponse
    {
        $validated = $request->validate([
            'method' => ['required', Rule::in(['mobile_money', 'bank'])],
            'network' => ['required_if:method,mobile_money', 'nullable', Rule::in(array_keys(RestaurantPayoutAccounts::NETWORKS))],
            'phone' => ['required_if:method,mobile_money', 'nullable', 'string', 'max:30'],
            'bank_name' => ['required_if:method,bank', 'nullable', 'string', 'max:80'],
            'account_number' => ['required_if:method,bank', 'nullable', 'string', 'max:50'],
            'holder_name' => ['required', 'string', 'max:120'],
        ]);

        $model = $this->ownedRestaurant($request, $restaurant);
        $this->payouts->submit($model, $this->user($request), $validated, $this->kyc);

        return ApiResponse::data($this->kyc->overview($model), status: 201);
    }

    private function ownedRestaurant(Request $request, string $publicId): Restaurant
    {
        $restaurant = $this->restaurantFor($request, $publicId);

        $isOwner = RestaurantUser::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('user_id', $this->user($request)->id)
            ->where('role', 'owner')
            ->exists();

        if (! $isOwner) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('Only the restaurant owner can see or change this.'));
        }

        return $restaurant;
    }
}

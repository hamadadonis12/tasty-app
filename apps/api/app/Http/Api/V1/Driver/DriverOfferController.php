<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Dispatch\OfferAcceptance;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\DriverDeliveryResource;
use App\Http\Api\V1\Resources\OfferResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\DispatchOffer;
use App\Models\Driver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The driver's offers.
 *
 * There is no create action here, and there is no route that would reach one.
 * Offers are made by the dispatcher; a driver can only answer them. That
 * absence is the design, and a test asserts the route does not exist.
 */
final class DriverOfferController extends Controller
{
    public function __construct(private readonly OfferAcceptance $acceptance) {}

    public function index(Request $request): JsonResponse
    {
        $offers = DispatchOffer::query()
            ->where('driver_id', $this->driver($request)->id)
            ->where('status', 'offered')
            ->where('expires_at', '>', now())
            ->with(['delivery.order.branch.restaurant', 'delivery.order.address'])
            ->orderBy('expires_at')
            ->get();

        return ApiResponse::data(
            $offers->map(fn (DispatchOffer $o): array => OfferResource::make($o))->all()
        );
    }

    public function accept(Request $request, string $offer): JsonResponse
    {
        $delivery = $this->acceptance->accept(
            $this->findOwn($request, $offer),
            $this->driver($request),
        );

        return ApiResponse::data(
            DriverDeliveryResource::make($delivery->load(['order.items', 'order.branch.restaurant', 'order.address', 'order.customer', 'handoverCode']))
        );
    }

    public function decline(Request $request, string $offer): JsonResponse
    {
        $this->acceptance->decline($this->findOwn($request, $offer), $this->driver($request));

        return ApiResponse::data(['status' => 'declined']);
    }

    /**
     * Look the offer up scoped to this driver.
     *
     * Scoping the query rather than fetching and then comparing means an offer
     * belonging to someone else is indistinguishable from one that does not
     * exist, so offer ids cannot be probed.
     */
    private function findOwn(Request $request, string $publicId): DispatchOffer
    {
        $offer = DispatchOffer::where('public_id', $publicId)
            ->where('driver_id', $this->driver($request)->id)
            ->with('delivery.order.branch')
            ->first();

        if ($offer === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $offer;
    }

    private function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }
}

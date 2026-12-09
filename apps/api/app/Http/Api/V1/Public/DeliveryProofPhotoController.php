<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Public;

use App\Application\Deliveries\DeliveryProofs;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use Illuminate\Http\Response;

/**
 * Serves a proof-of-delivery photo behind a signed, short-lived link
 * (feature #41). The signature is checked by the `signed` middleware before
 * this runs; a photo removed by retention answers not found.
 */
final class DeliveryProofPhotoController extends Controller
{
    public function __invoke(string $delivery, DeliveryProofs $proofs): Response
    {
        $model = Delivery::query()->where('public_id', $delivery)->first();

        if ($model === null || $model->getAttribute('proof_photo_path') === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return new Response($proofs->bytes($model), 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline; filename="delivery.jpg"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

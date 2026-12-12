<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Public;

use App\Application\Disputes\DisputePhotos;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use App\Models\DisputePhoto;
use Illuminate\Http\Response;

/**
 * Serves a photo from a customer's problem report behind a signed,
 * short-lived link (plan S2), as proof-of-delivery photos are served. The
 * signature is checked by the `signed` middleware before this runs; a photo
 * removed by retention answers not found.
 */
final class DisputePhotoController extends Controller
{
    public function __invoke(string $photo, DisputePhotos $photos): Response
    {
        $model = DisputePhoto::query()->where('public_id', $photo)->first();

        if ($model === null || $model->getAttribute('path') === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return new Response($photos->bytes($model), 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline; filename="photo.jpg"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

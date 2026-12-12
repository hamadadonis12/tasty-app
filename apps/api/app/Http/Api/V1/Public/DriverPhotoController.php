<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Public;

use App\Application\Drivers\DriverPhoto;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

/**
 * The driver's profile photo behind a signed, short-lived link (enterprise
 * gaps B2). The signature is checked by the `signed` middleware before this
 * runs. Only an approved "photo of you" is served, as a small re-encoded
 * JPEG; anything else answers not found.
 */
final class DriverPhotoController extends Controller
{
    public function __invoke(string $document, DriverPhoto $photos): Response
    {
        $bytes = $photos->thumbnail($document) ?? throw DomainException::of(ErrorCode::NotFound);

        return new Response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline; filename="driver.jpg"',
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Drivers\DriverAgreements;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The driver agreement as the driver app shows it (tracker G-121): the
 * version in force, and whether this driver has accepted it.
 */
final class DriverAgreementController extends Controller
{
    public function __construct(private readonly DriverAgreements $agreements) {}

    public function show(Request $request): JsonResponse
    {
        $driver = $this->driver($request);
        $agreement = $this->agreements->inForce();
        $accepted = $agreement === null ? null : $this->agreements->acceptanceOf($driver, $agreement);

        return ApiResponse::data([
            // Null while no terms have ever been published: nothing to accept.
            'agreement' => $agreement === null ? null : [
                'version' => $agreement->version,
                'title' => $agreement->title,
                'body' => $agreement->body,
                'language' => $agreement->language,
                'published_at' => $agreement->published_at?->toIso8601String(),
            ],
            'accepted' => $accepted !== null,
            'accepted_at' => $accepted?->accepted_at->toIso8601String(),
            'must_accept' => $agreement !== null && $accepted === null,
        ]);
    }

    /**
     * Accept the version shown. The version read is sent back, so a newer
     * one published meanwhile is not accepted unseen.
     */
    public function accept(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'version' => ['required', 'string', 'max:40'],
        ]);

        $driver = $this->driver($request);
        $acceptance = $this->agreements->accept(
            $driver,
            $validated['version'],
            $request->ip(),
            $request->userAgent(),
            $request->header('X-Device-Id'),
        );

        return ApiResponse::data([
            'version' => $validated['version'],
            'accepted' => true,
            'accepted_at' => $acceptance->accepted_at->toIso8601String(),
            'must_accept' => false,
        ]);
    }

    private function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }
}

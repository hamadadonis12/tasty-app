<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Drivers\DriverDocuments;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A driver's own identity papers: upload them, and see where review stands.
 *
 * The listing says what was sent and what the reviewer decided - never where
 * the file is kept. A driver has no reason to download their own passport
 * back, and an endpoint that serves the file is one more way to leak it.
 */
final class DriverDocumentController extends Controller
{
    public function __construct(private readonly DriverDocuments $documents) {}

    public function index(Request $request): JsonResponse
    {
        $documents = DriverDocument::where('driver_id', $this->driver($request)->id)
            ->where('status', '!=', 'superseded')
            ->latest('id')
            ->get();

        return ApiResponse::data($documents->map(fn (DriverDocument $d): array => self::present($d))->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', Rule::in(DriverDocuments::TYPES)],
            // 8 MB: a phone photo of a card, with room to spare.
            'file' => ['required', 'file', 'mimetypes:image/jpeg,image/png,application/pdf', 'max:8192'],
            // The date printed on the card (audit G-121).
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after:today'],
        ]);

        $document = $this->documents->upload(
            $this->driver($request),
            $validated['type'],
            $validated['file'],
            $validated['expires_on'] ?? null,
        );

        return ApiResponse::data(self::present($document), status: 201);
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(DriverDocument $document): array
    {
        return [
            'id' => $document->public_id,
            'type' => $document->type,
            'status' => $document->status,
            'review_note' => $document->review_note,
            'expires_on' => $document->getAttribute('expires_on')?->format('Y-m-d'),
            'uploaded_at' => $document->created_at?->toIso8601String(),
            'reviewed_at' => $document->reviewed_at?->toIso8601String(),
            // Deleted a set time after the decision (G-71).
            'file_removed_at' => $document->getAttribute('file_removed_at')?->toIso8601String(),
        ];
    }

    private function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }
}

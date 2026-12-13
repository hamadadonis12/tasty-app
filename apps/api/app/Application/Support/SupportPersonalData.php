<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Privacy\PersonalDataSection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The help requests this person opened, for "Download my data" (staging QA
 * Q2): reference, topic, what they wrote, where it stands and when.
 */
final class SupportPersonalData implements PersonalDataSection
{
    public function key(): string
    {
        return 'support_cases';
    }

    /** @return list<array{reference: string, topic: string, message: string|null, status: string, opened_at: string}> */
    public function export(int $userId, ?int $customerId): array
    {
        return DB::table('support_cases')
            ->where('requester_id', $userId)
            ->orderBy('id')
            ->get(['reference', 'topic_code', 'message', 'status', 'opened_at'])
            ->map(fn (object $row): array => [
                'reference' => (string) $row->reference,
                'topic' => (string) $row->topic_code,
                'message' => $row->message === null ? null : (string) $row->message,
                'status' => (string) $row->status,
                'opened_at' => Carbon::parse((string) $row->opened_at)->toIso8601String(),
            ])->values()->all();
    }
}

<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Application\Privacy\PersonalDataSection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The notifications inbox, for "Download my data" (staging QA Q2): every
 * message, in the reader's language, newest first, and whether it was read.
 */
final class NotificationsPersonalData implements PersonalDataSection
{
    public function key(): string
    {
        return 'notifications';
    }

    /** @return list<array{type: string, title: string, body: string, read: bool, at: string}> */
    public function export(int $userId, ?int $customerId): array
    {
        $english = str_starts_with(app()->getLocale(), 'en');

        return DB::table('user_notifications')
            // A message to many people keeps its words on the broadcast.
            ->leftJoin('broadcasts', 'broadcasts.id', '=', 'user_notifications.broadcast_id')
            ->where('user_notifications.user_id', $userId)
            ->orderByDesc('user_notifications.id')
            ->get(['user_notifications.type', 'user_notifications.title_key', 'user_notifications.body_key', 'user_notifications.replace',
                'user_notifications.read_at', 'user_notifications.created_at',
                'broadcasts.title_en', 'broadcasts.body_en', 'broadcasts.title_fr', 'broadcasts.body_fr'])
            ->map(function (object $row) use ($english): array {
                $replace = json_decode((string) ($row->replace ?? '{}'), true) ?: [];
                $broadcast = $row->title_en !== null;

                return [
                    'type' => (string) $row->type,
                    'title' => $broadcast ? (string) ($english ? $row->title_en : $row->title_fr) : __((string) $row->title_key, $replace),
                    'body' => $broadcast ? (string) ($english ? $row->body_en : $row->body_fr) : __((string) $row->body_key, $replace),
                    'read' => $row->read_at !== null,
                    'at' => Carbon::parse((string) $row->created_at)->toIso8601String(),
                ];
            })->values()->all();
    }
}

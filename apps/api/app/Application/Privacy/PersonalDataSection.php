<?php

declare(strict_types=1);

namespace App\Application\Privacy;

/**
 * One module's part of "Download my data" (audit G-128, staging QA Q2).
 *
 * The export is put together by the Customers module, but the notifications
 * inbox, push devices, support cases and ratings live in other modules. Each
 * of those modules writes one of these and registers it under the
 * "privacy.personal_data" tag (AppServiceProvider), so the export can list
 * everything without reading another module's tables.
 */
interface PersonalDataSection
{
    /** The key this part has in the export, e.g. "notifications". */
    public function key(): string;

    /**
     * What this module keeps about the person, in plain values: no internal
     * ids, no secrets (a push token is not shown, only that the phone has one).
     *
     * @return list<array<string, mixed>>|array<string, mixed>
     */
    public function export(int $userId, ?int $customerId): array;
}

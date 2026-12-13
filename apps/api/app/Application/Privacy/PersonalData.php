<?php

declare(strict_types=1);

namespace App\Application\Privacy;

/**
 * Every module's part of "Download my data", by key (staging QA Q2).
 *
 * The export used to leave out the notifications inbox, the phones signed
 * in, the push devices and more, while it said "Everything TastyLife keeps".
 * A module that keeps something about a person adds a PersonalDataSection
 * rather than the export reaching into its tables.
 */
final class PersonalData
{
    public const TAG = 'privacy.personal_data';

    /** @param  iterable<PersonalDataSection>  $sections */
    public function __construct(private readonly iterable $sections) {}

    /** @return array<string, array<mixed>> */
    public function export(int $userId, ?int $customerId): array
    {
        $out = [];
        foreach ($this->sections as $section) {
            $out[$section->key()] = $section->export($userId, $customerId);
        }
        ksort($out);

        return $out;
    }
}

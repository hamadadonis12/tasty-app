<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Domain\Customers\PhoneNumber;
use App\Domain\Drivers\KycStatus;
use App\Models\Driver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * The administrators' driver roster filters, shared by the drivers page and
 * the drivers download (tracker G-129), so both hold the same rows.
 */
final class AdminDriverSearch
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'kyc_status' => ['nullable', Rule::in(array_map(fn ($s) => $s->value, KycStatus::cases()))],
            'availability' => ['nullable', Rule::in(['online', 'offline'])],
            'search' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * Unordered; the caller orders and pages.
     *
     * @param  array<string, mixed>  $filters  validated against rules()
     * @return Builder<Driver>
     */
    public function query(array $filters, ?string $connection = null): Builder
    {
        $term = trim((string) ($filters['search'] ?? ''));
        // Typed text is searched for literally: "%" is not "everyone".
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
        // A phone number is matched whole, through its fingerprint: numbers
        // are stored encrypted (G-71), so part of one cannot be searched.
        $phone = preg_match('/^\+?[\d\s().-]{6,}$/', $term) === 1 ? PhoneNumber::tryParse($term)?->e164 : null;

        return Driver::on($connection)
            ->when(isset($filters['kyc_status']), fn ($q) => $q->where('kyc_status', $filters['kyc_status']))
            ->when(isset($filters['availability']), fn ($q) => $q->where('availability', $filters['availability']))
            ->when($term !== '', fn ($q) => $q->whereHas(
                'user',
                fn ($u) => $u->where(fn ($w) => $w->where('name', 'ilike', $like)->when($phone !== null, fn ($p) => $p->orWhere(fn ($n) => $n->wherePhone($phone))))
            ));
    }
}

<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Cities\CityDirectory;
use App\Domain\Customers\PhoneNumber;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Finding a customer, for support (tracker G-129).
 *
 * By phone number written the way people say it ("089 123 4567"), by name
 * or by email. The customers page and the customers download read the same
 * filters through here, so a file holds exactly the people the page listed.
 */
final class CustomerDirectory
{
    public function __construct(private readonly CityDirectory $cities) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:120'],
            // active | suspended (the login is stopped)
            'status' => ['nullable', 'string', 'in:active,suspended'],
            // Joined on these days, on the default city's clock (G-117).
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * Unordered; the caller orders and pages.
     *
     * @param  array<string, mixed>  $filters  validated against rules()
     * @return Builder<Customer>
     */
    public function query(array $filters, ?string $connection = null): Builder
    {
        $query = Customer::on($connection);

        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            // Typed text is searched for literally: "%" is not "everyone".
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
            $phone = null;
            if (preg_match('/\d{6,}/', (string) preg_replace('/\D/', '', $term)) === 1) {
                try {
                    $phone = PhoneNumber::parse($term)->e164;
                } catch (\Throwable) {
                    // Not a phone number; the other matches still apply.
                }
            }

            // Part of a number only from six digits: "243" is everyone.
            $digits = (string) preg_replace('/\D/', '', $term);

            $query->where(fn ($q) => $q
                ->where('name', 'ilike', $like)
                ->orWhere('email', 'ilike', $like)
                ->when(strlen($digits) >= 6, fn ($q) => $q->orWhere('phone', 'ilike', $like))
                ->when($phone !== null, fn ($q) => $q->orWhere('phone', $phone)));
        }

        if (($filters['status'] ?? null) === 'suspended') {
            $query->whereHas('user', fn ($u) => $u->whereNotNull('suspended_at'));
        } elseif (($filters['status'] ?? null) === 'active') {
            $query->whereHas('user', fn ($u) => $u->whereNull('suspended_at'));
        }

        $tz = $this->cities->timezone(null);
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse((string) $filters['from'], $tz)->startOfDay()->utc());
        }
        if (isset($filters['to'])) {
            $query->where('created_at', '<', Carbon::parse((string) $filters['to'], $tz)->addDay()->startOfDay()->utc());
        }

        return $query;
    }
}

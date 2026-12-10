<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Application\Cities\CityDirectory;
use App\Domain\Customers\PhoneNumber;
use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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
            // active | suspended (the login is stopped by support) | deleted
            // (the customer deleted their account, NF-166)
            'status' => ['nullable', 'string', 'in:active,suspended,deleted'],
            // Joined on these days, on the default city's clock (G-117).
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** Whether the database has pg_trgm, asked once per connection and process. */
    private static array $contains = [];

    /**
     * The phone number in a search: E.164, null for digits that are not a
     * valid number, false when the search is not a phone number at all
     * (it has letters, or fewer than six digits).
     */
    public static function phoneIn(string $term): string|false|null
    {
        if (preg_match('/^\+?[\d\s().-]+$/', $term) !== 1 || strlen((string) preg_replace('/\D/', '', $term)) < 6) {
            return false;
        }

        try {
            return PhoneNumber::parse($term)->e164;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function containsSearch(?string $connection = null): bool
    {
        $name = $connection ?? (string) config('database.default');

        return self::$contains[$name] ??= DB::connection($connection)
            ->selectOne("select 1 as present from pg_extension where extname = 'pg_trgm'") !== null;
    }

    private static function escape(string $text): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text);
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
            $phone = self::phoneIn($term);

            if ($phone !== false) {
                // A phone number: one exact, indexed lookup (review M3). A
                // number that is not a valid one finds nobody.
                // Through the fingerprint: the number is encrypted (G-71).
                $query->wherePhone($phone ?? '');
            } elseif (self::containsSearch($connection)) {
                // Any part of the name or email, served by the trigram
                // indexes. Typed text is searched for literally: "%" is not
                // "everyone".
                $like = '%'.self::escape($term).'%';
                $query->where(fn ($q) => $q->where('name', 'ilike', $like)->orWhere('email', 'ilike', $like));
            } else {
                // Without pg_trgm: the start of the name or email, served by
                // the lower() prefix indexes.
                $prefix = self::escape(mb_strtolower($term)).'%';
                $query->where(fn ($q) => $q->whereRaw('lower(name) like ?', [$prefix])->orWhereRaw('lower(email) like ?', [$prefix]));
            }
        }

        if (($filters['status'] ?? null) === 'suspended') {
            $query->whereHas('user', fn ($u) => $u->whereNotNull('suspended_at')->whereNull('account_deleted_at'));
        } elseif (($filters['status'] ?? null) === 'active') {
            $query->whereHas('user', fn ($u) => $u->whereNull('suspended_at'));
        } elseif (($filters['status'] ?? null) === 'deleted') {
            $query->where(fn ($q) => $q->whereDoesntHave('user')->orWhereHas('user', fn ($u) => $u->whereNotNull('account_deleted_at')));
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

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Casts\EncryptedAddressJson;
use App\Casts\EncryptedText;
use App\Support\Security\BlindIndex;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Encrypts phone numbers and delivery addresses already in the database
 * (tracker G-71), and re-encrypts them after a key change.
 *
 * Safe to stop and run again at any time: each row is handled on its own,
 * in batches by id, and a row already done is skipped. Runs hourly from the
 * scheduler as well, which also sweeps up any plain value a container of the
 * previous release wrote during a deploy. Nothing is ever read in plain text
 * by the application in between: EncryptedText reads both.
 *
 *   privacy:encrypt-contacts            encrypt what is still plain
 *   privacy:encrypt-contacts --check    count what is still plain, change nothing
 *   privacy:encrypt-contacts --rotate   after APP_KEY or BLIND_INDEX_KEY changed:
 *                                       re-encrypt under the new APP_KEY and
 *                                       recompute every fingerprint; then the
 *                                       previous keys can be removed
 *   privacy:encrypt-contacts --decrypt  back to plain text (rollback only)
 */
final class EncryptContactData extends Command
{
    protected $signature = 'privacy:encrypt-contacts
        {--batch=500 : Rows per batch}
        {--check : Only count rows still to do}
        {--rotate : Re-encrypt under the current keys}
        {--decrypt : Write every value back in plain text (rollback)}';

    protected $description = 'Encrypt phone numbers and addresses still stored in plain text (G-71)';

    /** Tables with an encrypted phone and its fingerprint. */
    public const PHONE_TABLES = ['users', 'customers', 'otp_codes', 'pending_registrations'];

    /** Text columns encrypted without a fingerprint. */
    public const TEXT_COLUMNS = [
        'customer_addresses' => ['address', 'building', 'unit', 'floor', 'landmark', 'instructions'],
    ];

    /** JSON address columns whose street and directions are encrypted. */
    public const JSON_COLUMNS = [
        'orders' => 'address_snapshot',
        'pending_registrations' => 'address',
    ];

    /**
     * Other values encrypted with APP_KEY that --rotate re-encrypts too, so
     * the previous key can really be retired (docs/ops/secrets.md).
     */
    public const OTHER_ENCRYPTED = [
        'users' => ['two_factor_secret', 'two_factor_recovery_codes'],
        'driver_documents' => ['file_path'],
        'partner_webhook_endpoints' => ['secret'],
    ];

    private ?Encrypter $currentOnly = null;

    public function handle(): int
    {
        $mode = match (true) {
            (bool) $this->option('decrypt') => 'decrypt',
            (bool) $this->option('rotate') => 'rotate',
            (bool) $this->option('check') => 'check',
            default => 'encrypt',
        };
        $batch = max(1, (int) $this->option('batch'));
        $total = 0;

        foreach (self::PHONE_TABLES as $table) {
            $total += $this->report("{$table}.phone", $this->phones($table, $mode, $batch));
        }

        foreach (self::TEXT_COLUMNS as $table => $columns) {
            $total += $this->report($table.'.'.implode('/', $columns), $this->texts($table, $columns, $mode, $batch));
        }

        foreach (self::JSON_COLUMNS as $table => $column) {
            $total += $this->report("{$table}.{$column}", $this->addresses($table, $column, $mode, $batch));
        }

        if ($mode === 'rotate') {
            foreach (self::OTHER_ENCRYPTED as $table => $columns) {
                $total += $this->report($table.'.'.implode('/', $columns), $this->texts($table, $columns, $mode, $batch));
            }
        }

        if ($mode === 'check') {
            $this->line($total === 0 ? 'Nothing left to encrypt.' : "{$total} row(s) still to encrypt.");

            return $total === 0 ? self::SUCCESS : self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function report(string $what, int $count): int
    {
        if ($count > 0) {
            $verb = match (true) {
                (bool) $this->option('decrypt') => 'decrypted',
                (bool) $this->option('rotate') => 're-encrypted',
                (bool) $this->option('check') => 'still to encrypt',
                default => 'encrypted',
            };
            $this->line("{$what}: {$count} row(s) {$verb}.");
        }

        return $count;
    }

    private function phones(string $table, string $mode, int $batch): int
    {
        $query = DB::table($table)->select(['id', 'phone', 'phone_hash'])->whereNotNull('phone');

        if ($mode === 'encrypt' || $mode === 'check') {
            $query->where(fn ($q) => $q->whereNull('phone_hash')->orWhere('phone', 'not like', EncryptedText::PREFIX.'%'));
        }

        return $this->each($query, $table, $mode, $batch, function (object $row) use ($mode): ?array {
            $plain = EncryptedText::decrypt($row->phone);
            $hash = BlindIndex::phone($plain);

            return match ($mode) {
                'decrypt' => EncryptedText::looksEncrypted((string) $row->phone) ? ['phone' => $plain] : null,
                'rotate' => $this->needsRotation((string) $row->phone) || $row->phone_hash !== $hash
                    ? ['phone' => $this->encryptCurrent($plain), 'phone_hash' => $hash]
                    : null,
                default => ['phone' => EncryptedText::looksEncrypted((string) $row->phone) ? $row->phone : EncryptedText::encrypt($plain), 'phone_hash' => $hash],
            };
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function texts(string $table, array $columns, string $mode, int $batch): int
    {
        $query = DB::table($table)->select(['id', ...$columns]);

        if ($mode === 'encrypt' || $mode === 'check') {
            $query->where(function ($q) use ($columns): void {
                foreach ($columns as $column) {
                    $q->orWhere(fn ($c) => $c->whereNotNull($column)->where($column, 'not like', EncryptedText::PREFIX.'%'));
                }
            });
        }

        return $this->each($query, $table, $mode, $batch, function (object $row) use ($columns, $mode): ?array {
            $changes = [];

            foreach ($columns as $column) {
                $stored = $row->{$column};
                if ($stored === null) {
                    continue;
                }
                $stored = (string) $stored;
                $encrypted = EncryptedText::looksEncrypted($stored);

                if ($mode === 'decrypt' && $encrypted) {
                    $changes[$column] = EncryptedText::decrypt($stored);
                } elseif ($mode === 'rotate' && $encrypted && $this->needsRotation($stored)) {
                    $changes[$column] = $this->encryptCurrent(EncryptedText::decrypt($stored));
                } elseif ($mode === 'encrypt' && ! $encrypted) {
                    $changes[$column] = EncryptedText::encrypt($stored);
                }
            }

            return $changes === [] ? null : $changes;
        });
    }

    private function addresses(string $table, string $column, string $mode, int $batch): int
    {
        $query = DB::table($table)->select(['id', $column])->whereNotNull($column);

        if ($mode === 'encrypt' || $mode === 'check') {
            $query->whereRaw("({$column}->>'".EncryptedAddressJson::MARKER."') is null");
        }

        return $this->each($query, $table, $mode, $batch, function (object $row) use ($column, $mode): ?array {
            $address = json_decode((string) $row->{$column}, true);
            if (! is_array($address)) {
                return null;
            }

            if ($mode === 'decrypt') {
                return [$column => json_encode(EncryptedAddressJson::reveal($address))];
            }

            if ($mode === 'rotate') {
                $stale = false;
                foreach (EncryptedAddressJson::SENSITIVE as $part) {
                    $value = $address[$part] ?? null;
                    $stale = $stale || (is_string($value) && EncryptedText::looksEncrypted($value) && $this->needsRotation($value));
                }
                if (! $stale) {
                    return null;
                }
                $plain = EncryptedAddressJson::reveal($address);
                foreach (EncryptedAddressJson::SENSITIVE as $part) {
                    if (isset($plain[$part]) && is_scalar($plain[$part])) {
                        $plain[$part] = $this->encryptCurrent((string) $plain[$part]);
                    }
                }

                return [$column => json_encode([...$plain, EncryptedAddressJson::MARKER => 1])];
            }

            return [$column => json_encode(EncryptedAddressJson::conceal($address))];
        });
    }

    /**
     * Row by row in batches by id; a row leaves the filter as it is done, so
     * paging by id (never by offset) is what keeps a re-run correct.
     *
     * @param  callable(object): (array<string, mixed>|null)  $change
     */
    private function each(Builder $query, string $table, string $mode, int $batch, callable $change): int
    {
        if ($mode === 'check') {
            return $query->count();
        }

        $done = 0;

        $query->orderBy('id')->chunkById($batch, function ($rows) use ($table, $change, &$done): void {
            DB::transaction(function () use ($rows, $table, $change, &$done): void {
                foreach ($rows as $row) {
                    $changes = $change($row);
                    if ($changes !== null) {
                        DB::table($table)->where('id', $row->id)->update($changes);
                        $done++;
                    }
                }
            });
        });

        return $done;
    }

    /** Whether a ciphertext was made with a previous APP_KEY. */
    private function needsRotation(string $ciphertext): bool
    {
        if (! EncryptedText::looksEncrypted($ciphertext)) {
            return false;
        }

        try {
            $this->currentOnly()->decryptString($ciphertext);

            return false;
        } catch (\Throwable) {
            return true;
        }
    }

    private function encryptCurrent(?string $plain): ?string
    {
        return $plain === null ? null : $this->currentOnly()->encryptString($plain);
    }

    /** An encrypter that knows only the current APP_KEY. */
    private function currentOnly(): Encrypter
    {
        if ($this->currentOnly === null) {
            $key = (string) config('app.key');
            if (Str::startsWith($key, 'base64:')) {
                $key = (string) base64_decode(substr($key, 7));
            }
            $this->currentOnly = new Encrypter($key, (string) config('app.cipher'));
        }

        return $this->currentOnly;
    }
}

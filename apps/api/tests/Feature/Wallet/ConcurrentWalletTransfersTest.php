<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Application\Wallet\WalletLedger;
use App\Domain\Accounts\Role;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\User;
use App\Models\WalletAccount;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Two transfers from the same wallet at the same instant (docs/ops/
 * wallet.md): the balance covers one of them, never both.
 *
 * Real overlap, not a sequential imitation: the test holds the sender's
 * account row locked on a connection of its own, starts two separate
 * processes that each try to send, waits until both are stuck on the lock,
 * then lets go. Whatever order they wake in, the ledger must let exactly one
 * through and refuse the other, and the balances must add up afterwards.
 *
 * Cannot use RefreshDatabase: the other processes could never see rows held
 * in its open transaction. DatabaseTruncation commits.
 */
final class ConcurrentWalletTransfersTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        $this->allowAuditTruncation();
    }

    protected function afterTruncatingDatabase(): void
    {
        $this->restoreAuditTruncationGuard();
    }

    protected function tearDown(): void
    {
        $this->allowAuditTruncation();
        DB::statement('truncate table wallet_entries, wallet_transactions, wallet_transfers, wallet_accounts, customers, users restart identity cascade');
        $this->restoreAuditTruncationGuard();

        parent::tearDown();
    }

    private function dsn(): string
    {
        $c = config('database.connections.pgsql');

        return sprintf('host=%s port=%s dbname=%s user=%s password=%s', $c['host'], $c['port'], $c['database'], $c['username'], $c['password']);
    }

    private function customer(string $phone): Customer
    {
        $login = User::factory()->withRole(Role::Customer)->create();

        return Customer::factory()->create(['phone' => $phone, 'user_id' => $login->id]);
    }

    #[Test]
    public function two_transfers_at_once_cannot_spend_the_same_money(): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Needs the pcntl extension to run two senders at once.');
        }

        $this->seedRoles();
        config(['wallet.enabled' => true, 'wallet.transfers_enabled' => true]);
        $alice = $this->customer('+243850000011');
        $bob = $this->customer('+243850000012');
        $carol = $this->customer('+243850000013');

        $ledger = app(WalletLedger::class);
        $ledger->post(WalletTransaction::ADJUSTMENT, 'fund-alice', 'CDF', [
            [$ledger->customerAccount((int) $alice->id), 600_000],
            [$ledger->platformAccount(WalletAccount::ADJUSTMENTS), -600_000],
        ]);
        $aliceAccount = $ledger->customerAccount((int) $alice->id);
        $ledger->customerAccount((int) $bob->id);
        $ledger->customerAccount((int) $carol->id);

        // Hold Alice's account so both senders queue behind it.
        $gate = pg_connect($this->dsn(), PGSQL_CONNECT_FORCE_NEW);
        $results = [];
        $children = [];

        try {
            pg_query($gate, 'BEGIN');
            pg_query($gate, 'select id from wallet_accounts where id = '.(int) $aliceAccount->id.' for update');

            // Children open their own connections; none may share ours.
            DB::disconnect();

            foreach (['bob' => (int) $bob->id, 'carol' => (int) $carol->id] as $name => $recipientId) {
                $file = tempnam(sys_get_temp_dir(), 'wallet-race-');
                $pid = pcntl_fork();

                if ($pid === 0) {
                    $this->sendInChild((int) $alice->id, $recipientId, 400_000, "race-{$name}", (string) $file);
                }

                $children[$pid] = $file;
            }

            // Both must be waiting on the lock before it is let go, or they
            // never overlapped and this proves nothing.
            $waiting = 0;
            for ($i = 0; $i < 100 && $waiting < 2; $i++) {
                usleep(50_000);
                $row = pg_fetch_row(pg_query($gate, "select count(*) from pg_stat_activity where wait_event_type = 'Lock' and query ilike '%wallet_accounts%for update%'"));
                $waiting = (int) ($row[0] ?? 0);
            }
            $this->assertSame(2, $waiting, 'Both senders should have been waiting on the account lock at the same time.');

            pg_query($gate, 'COMMIT');
        } finally {
            @pg_query($gate, 'ROLLBACK');
            @pg_close($gate);

            foreach ($children as $pid => $file) {
                pcntl_waitpid($pid, $status);
                $results[] = trim((string) file_get_contents($file));
                @unlink($file);
            }
            DB::reconnect();
        }

        sort($results);
        $this->assertSame(['ok', 'refused:WALLET_INSUFFICIENT_FUNDS'], $results, 'Exactly one transfer may go through.');
        $this->assertSame(200_000, $ledger->balanceFor((int) $alice->id));
        $this->assertSame(400_000, $ledger->balanceFor((int) $bob->id) + $ledger->balanceFor((int) $carol->id));
        $this->assertSame([], $ledger->check());
    }

    /** Runs in the forked process: one transfer, the outcome to a file, then gone. */
    private function sendInChild(int $from, int $to, int $amount, string $key, string $file): never
    {
        $outcome = 'error';

        try {
            DB::purge();
            DB::reconnect();
            $ledger = app(WalletLedger::class);
            $ledger->post(WalletTransaction::TRANSFER, $key, 'CDF', [
                [$ledger->customerAccount($from), -$amount],
                [$ledger->customerAccount($to), $amount],
            ]);
            $outcome = 'ok';
        } catch (DomainException $e) {
            $outcome = 'refused:'.$e->errorCode->value;
        } catch (\Throwable $e) {
            $outcome = 'error:'.$e->getMessage();
        }

        file_put_contents($file, $outcome);

        // No shutdown handlers, no destructors: the parent's test run and
        // database state are left exactly as they were.
        posix_kill(posix_getpid(), SIGKILL);

        exit(1);
    }
}

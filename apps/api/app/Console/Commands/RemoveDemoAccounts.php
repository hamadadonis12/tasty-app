<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Audit\AuditLogger;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Switch off every demo account on this server (audits N-05, RM-10).
 *
 * The demo seeder gives its accounts - administrators included - one shared
 * password and addresses under the reserved ".test" domain, which no real
 * person can own. On a live server those accounts are a door anyone who has
 * read the docs can open. This suspends them, ends their sessions and
 * replaces their password with a random one. Nothing is deleted, so orders
 * and the audit trail they appear in stay intact.
 *
 * Demo drivers are found by their contact email too: a driver whose sign-in
 * email was turned into a placeholder still has the ".test" address there
 * (PR #60 review), and they share the demo password and published phone
 * numbers like every other demo account.
 */
final class RemoveDemoAccounts extends Command
{
    protected $signature = 'demo:remove-accounts {--dry-run : List them without changing anything}';

    protected $description = 'Suspend every demo (.test) account and revoke its sessions';

    public function handle(AuditLogger $audit): int
    {
        $accounts = User::query()
            ->where(fn ($q) => $q
                ->whereRaw("lower(email) like '%.test'")
                ->orWhereIn('id', DB::table('drivers')
                    ->select('user_id')
                    ->whereRaw("lower(contact_email) like '%.test'")))
            ->whereNull('suspended_at')
            ->orderBy('id')
            ->get();

        if ($accounts->isEmpty()) {
            $this->info('No active demo accounts.');

            return self::SUCCESS;
        }

        foreach ($accounts as $user) {
            $this->line(($this->option('dry-run') ? '[dry run] ' : '').$user->email);

            if ($this->option('dry-run')) {
                continue;
            }

            DB::transaction(function () use ($user, $audit): void {
                $user->forceFill(['password' => Hash::make(Str::random(64))])->save();
                $user->suspend('Demo account switched off on this server');
                $audit->record('account.demo_disabled', $user, null);
            });
        }

        $this->info($this->option('dry-run')
            ? "{$accounts->count()} demo account(s) would be switched off."
            : "{$accounts->count()} demo account(s) switched off.");

        return self::SUCCESS;
    }
}

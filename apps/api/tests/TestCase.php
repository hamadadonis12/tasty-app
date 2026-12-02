<?php

declare(strict_types=1);

namespace Tests;

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Roles and permissions are seeded for every test that touches the
     * database. They are reference data, not fixtures: a test that asserts a
     * 403 is worthless if the permission simply did not exist.
     */
    protected function seedRoles(): void
    {
        /*
         * Run directly rather than through `db:seed`.
         *
         * That command is confirmable: under APP_ENV=production it asks
         * "do you really wish to run this?" and, unanswered, aborts without
         * seeding anything. The failure then surfaces much later as "there is
         * no role named tastylife_admin", which points nowhere near the cause.
         * The environment-specific tests need roles like any other, so the
         * seeder is invoked as an object.
         */
        (new RolesAndPermissionsSeeder)->run();
    }

    /**
     * Headers that make a request look like one of the first-party portals.
     *
     * Sanctum only starts a session for a request it recognises as coming from
     * a stateful frontend, which it decides from the Origin or Referer header.
     * Without one the SPA cookie path is never exercised and the test would be
     * checking a code path no browser takes.
     *
     * @return array<string, string>
     */
    protected function portalHeaders(string $origin = 'http://localhost:3000'): array
    {
        return ['Origin' => $origin, 'Referer' => $origin.'/'];
    }

    /**
     * Emulate the request boundary.
     *
     * Each real request builds a fresh application, so a guard resolves the
     * caller from scratch every time. A test process keeps one application
     * across many requests, and the guard caches the user it first resolved -
     * so without this, a revoked token appears to keep working and a test that
     * should catch that bug passes instead.
     */
    protected function forgetAuthenticatedUser(): void
    {
        $this->app['auth']->forgetGuards();
    }

    /**
     * Let a truncating test clean up despite the audit trail's guard.
     *
     * audit_logs refuses TRUNCATE (see the append-only migration), and
     * DatabaseTruncation empties every table between tests. The three tests
     * that need real transactions call these from beforeTruncatingDatabase /
     * afterTruncatingDatabase; as the table owner the test connection may
     * switch that one trigger off for the cleanup and straight back on.
     */
    protected function allowAuditTruncation(): void
    {
        \DB::statement('alter table audit_logs disable trigger audit_logs_no_truncate');
    }

    protected function restoreAuditTruncationGuard(): void
    {
        \DB::statement('alter table audit_logs enable trigger audit_logs_no_truncate');
    }
}

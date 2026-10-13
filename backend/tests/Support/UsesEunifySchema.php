<?php
namespace Tests\Support;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

/**
 * Test-database trait for EUnify.
 *
 * REPLACES RefreshDatabase, which cannot work here: RefreshDatabase runs
 * `migrate`, and this project deliberately has no migrations - the approved
 * EUnify_Final_Database.sql is the single schema definition.
 *
 * Instead:
 *   1. `php artisan eunify:test-db` loads that same SQL into `eunify_test` once.
 *   2. This trait verifies the schema is present and wraps every test in a
 *      transaction that is rolled back afterwards, so tests stay isolated.
 *
 * Production `eunify` is never touched by the test suite.
 */
trait UsesEunifySchema
{
    use DatabaseTransactions;

    protected function setUpUsesEunifySchema(): void
    {
        $database = config('database.connections.mysql.database');

        if ($database === 'eunify') {
            $this->markTestSkipped(
                'Tests are pointed at the production database "eunify". '.
                'Check phpunit.xml sets DB_DATABASE=eunify_test.'
            );
        }

        try {
            $hasRoles = DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.tables
                  WHERE table_schema = ? AND table_name = ?', [$database, 'roles']
            )->c;
        } catch (\Throwable $e) {
            $this->markTestSkipped(
                "Cannot reach the test database \"{$database}\": {$e->getMessage()}\n".
                "Run:  php artisan eunify:test-db"
            );
            return;
        }

        if (! $hasRoles) {
            $this->markTestSkipped(
                "The test database \"{$database}\" has no EUnify schema.\n".
                "Run this once:  php artisan eunify:test-db"
            );
        }
    }
}

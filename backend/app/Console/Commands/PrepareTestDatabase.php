<?php
namespace App\Console\Commands;

use App\Support\SqlScriptRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Config, DB};

/**
 * Creates and loads the automated-test database.
 *
 *     php artisan eunify:test-db
 *
 * It drops and recreates `eunify_test`, then replays the approved
 * EUnify_Final_Database.sql into it. The production `eunify` database is never
 * touched: this command refuses to run against it.
 *
 * Using the same SQL file as production keeps ONE schema definition. There are
 * no Laravel migrations by design, because a second definition could drift from
 * the approved 38-table design.
 */
class PrepareTestDatabase extends Command
{
    protected $signature = 'eunify:test-db
                            {--database=eunify_test : Name of the test database to build}';

    protected $description = 'Create the test database and load the approved EUnify schema into it';

    public function handle(): int
    {
        $database = $this->option('database');

        // Hard guard: never rebuild production.
        $production = Config::get('database.connections.mysql.database');
        if ($database === $production && $database !== 'eunify_test') {
            $this->error("Refusing to rebuild '{$database}' - it is the configured production database.");
            return self::FAILURE;
        }
        if ($database === 'eunify') {
            $this->error("Refusing to rebuild 'eunify'. That is the production database.");
            return self::FAILURE;
        }

        $schemaFile = SqlScriptRunner::locateSchemaFile();
        if (! $schemaFile) {
            $this->error('Could not find EUnify_Final_Database.sql.');
            $this->line('Expected it at: ' . base_path('../database/EUnify_Final_Database.sql'));
            return self::FAILURE;
        }
        $this->info("Schema source: {$schemaFile}");

        // Connect with no database selected so we can create it.
        Config::set('database.connections.eunify_bootstrap', array_merge(
            Config::get('database.connections.mysql'),
            ['database' => null]
        ));

        try {
            DB::connection('eunify_bootstrap')->statement("DROP DATABASE IF EXISTS `{$database}`");
            DB::connection('eunify_bootstrap')->statement(
                "CREATE DATABASE `{$database}` DEFAULT CHARACTER SET utf8mb4"
            );
        } catch (\Throwable $e) {
            $this->error('Could not create the database: ' . $e->getMessage());
            $this->line('Check DB_USERNAME / DB_PASSWORD in .env have CREATE privileges.');
            return self::FAILURE;
        }

        Config::set('database.connections.eunify_test_conn', array_merge(
            Config::get('database.connections.mysql'),
            ['database' => $database]
        ));

        try {
            $count = SqlScriptRunner::run($schemaFile, 'eunify_test_conn');
        } catch (\Throwable $e) {
            $this->error('Schema load failed: ' . $e->getMessage());
            return self::FAILURE;
        }

        $tables = DB::connection('eunify_test_conn')->selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = ?', [$database]
        )->c;
        $triggers = DB::connection('eunify_test_conn')->selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.triggers WHERE trigger_schema = ?', [$database]
        )->c;

        // EXPECTED COUNTS ARE DERIVED FROM THE CANONICAL SQL, not hardcoded.
        //
        // The literal 39 went stale the moment a feature added a table, and a
        // stale number reports a false problem on a perfectly good database.
        // Counting the CREATE statements in the file that just built this schema
        // means the expectation can never drift from the source of truth again.
        $schemaSql        = (string) file_get_contents($schemaFile);
        $expectedTables   = preg_match_all('/^CREATE TABLE /mi', $schemaSql);
        $expectedTriggers = preg_match_all('/^CREATE TRIGGER /mi', $schemaSql);

        $this->newLine();
        $this->info("Test database '{$database}' is ready.");
        $this->line("  statements executed : {$count}");
        $this->line("  tables              : {$tables}   (expect {$expectedTables})");
        $this->line("  triggers            : {$triggers}    (expect {$expectedTriggers})");

        if ((int) $tables !== (int) $expectedTables || (int) $triggers !== (int) $expectedTriggers) {
            $this->newLine();
            $this->warn('The live schema does not match the canonical SQL file. '
                      . 'Re-run this command, or check for statements that failed to execute.');
        }
        $this->newLine();
        $this->line('Now run:  php artisan test');

        return self::SUCCESS;
    }
}

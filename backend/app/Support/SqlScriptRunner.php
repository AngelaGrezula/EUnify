<?php
namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Executes the approved EUnify_Final_Database.sql against a chosen connection.
 *
 * WHY THIS EXISTS
 * ---------------
 * EUnify's schema is defined by ONE artifact: EUnify_Final_Database.sql. There
 * are deliberately no Laravel migrations, because a second schema definition
 * would be free to drift away from the approved 38-table design.
 *
 * The test suite still needs a real schema, so instead of duplicating it we
 * replay the same approved file into the test database. One source of truth.
 *
 * The file is not directly executable through PDO as-is, so this runner:
 *   - drops `CREATE DATABASE` / `USE` statements (the target DB is chosen by
 *     the caller, e.g. eunify_test rather than eunify)
 *   - honours `DELIMITER $$ ... DELIMITER ;` blocks so the six participant
 *     exclusivity triggers are created correctly
 *   - strips `--` comments and splits the remainder into statements
 */
class SqlScriptRunner
{
    /** Locate EUnify_Final_Database.sql wherever the project is extracted. */
    public static function locateSchemaFile(): ?string
    {
        foreach ([
            base_path('../database/EUnify_Final_Database.sql'),
            base_path('database/EUnify_Final_Database.sql'),
            base_path('../EUnify_Final_Database.sql'),
        ] as $candidate) {
            if (is_file($candidate)) {
                return realpath($candidate);
            }
        }
        return null;
    }

    /**
     * Run every statement in $path on $connection.
     * Returns the number of statements executed.
     */
    public static function run(string $path, string $connection): int
    {
        $statements = self::parse(file_get_contents($path));
        $pdo = DB::connection($connection)->getPdo();

        foreach ($statements as $sql) {
            $pdo->exec($sql);
        }
        return count($statements);
    }

    /** @return string[] executable statements, in order */
    public static function parse(string $sql): array
    {
        $statements = [];
        $buffer     = '';
        $delimiter  = ';';

        foreach (preg_split("/\r\n|\n|\r/", $sql) as $line) {
            $trimmed = trim($line);

            // Skip blank lines and full-line comments.
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }

            // DELIMITER is a client directive, not SQL. Track it, never send it.
            if (preg_match('/^DELIMITER\s+(\S+)/i', $trimmed, $m)) {
                $delimiter = $m[1];
                continue;
            }

            $buffer .= $line . "\n";

            if (! str_ends_with(rtrim($trimmed), $delimiter)) {
                continue;
            }

            // Complete statement: strip the trailing delimiter.
            $statement = rtrim(rtrim($buffer), $delimiter === ';' ? ";\n\r\t " : $delimiter." \n\r\t");
            $statement = trim($statement);
            $buffer    = '';

            if ($statement === '') {
                continue;
            }

            // The target database is chosen by the caller, so ignore any
            // CREATE DATABASE / USE in the script.
            if (preg_match('/^(CREATE\s+DATABASE|USE)\b/i', $statement)) {
                continue;
            }

            $statements[] = $statement;
        }

        return $statements;
    }
}

<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The rules the database itself keeps (append-only books, frozen returns, valid values), written once, the way SQLite writes them, and installed on
 * SQLite and on MariaDB. PostgreSQL has its own form in each migration.
 *
 * MariaDB gets the same rule, name and message. What differs is only how it is said there: text is compared letter for letter, as SQLite does, and
 * "UPDATE OF a, b" becomes "one of a and b really changed".
 */
final class Guards
{
    /** SQLite and MariaDB keep these rules in triggers written by this class. */
    public static function inTriggers(): bool
    {
        return DB::getDriverName() === 'sqlite' || self::onMariaDb();
    }

    public static function onMariaDb(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    /** @param string $trigger a CREATE TRIGGER statement for SQLite that refuses with RAISE(ABORT, ...) */
    public static function install(string $trigger): void
    {
        DB::unprepared(self::onMariaDb() ? self::forMariaDb($trigger) : $trigger);
    }

    public static function forMariaDb(string $trigger): string
    {
        $form = "/^\\s*CREATE TRIGGER (IF NOT EXISTS )?(\\w+) (BEFORE|AFTER) (INSERT|UPDATE|DELETE)(?: OF ([\\w, ]+?))? ON (\\w+)(?:\\s+WHEN (.+?))?\\s+BEGIN SELECT RAISE\\(ABORT, '((?:[^']|'')*)'\\); END\\s*$/s";
        if (preg_match($form, $trigger, $part) !== 1 || str_contains($part[8], '\\')) {
            throw new InvalidArgumentException('This rule cannot be written for MariaDB: '.mb_substr($trigger, 0, 200));
        }
        [, $unlessThere, $name, $when, $event, $only, $table, $condition, $message] = $part;

        $refuse = "SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = '{$message}'";
        $tests = [];
        if ($only !== '') {
            $tests[] = '('.implode(' OR ', array_map(fn (string $c) => 'NOT ('.self::same('NEW.`'.trim($c).'`', 'OLD.`'.trim($c).'`').')', explode(',', $only))).')';
        }
        if ($condition !== '') {
            $tests[] = '('.self::condition($condition).')';
        }
        $body = $tests === [] ? $refuse : 'IF '.implode(' AND ', $tests)." THEN {$refuse}; END IF";

        return "CREATE TRIGGER {$unlessThere}{$name} {$when} {$event} ON {$table} FOR EACH ROW {$body}";
    }

    private static function condition(string $sql): string
    {
        $column = '(?:NEW|OLD)\.`\w+`';
        $changes = [
            '/\b(NEW|OLD)\."?(\w+)"?/' => '$1.`$2`',
            '/\blength\(/' => 'char_length(',
            "/({$column}) GLOB '\\[A-Z\\]\\[A-Z\\]\\[A-Z\\]'/" => "BINARY $1 REGEXP '^[A-Z]{3}$'",
            "/({$column}) IS NOT ({$column})/" => 'NOT (BINARY $1 <=> BINARY $2)',
            "/({$column}) IS ({$column})/" => 'BINARY $1 <=> BINARY $2',
            "/({$column}) = upper\\(({$column})\\)/" => 'BINARY $1 = BINARY upper($2)',
            "/({$column})(?= (?:=|<>) '| (?:NOT )?IN \\(')/" => 'BINARY $1',
        ];
        foreach ($changes as $from => $to) {
            $sql = (string) preg_replace($from, $to, $sql);
        }
        // The rule looks at another row: whoever is changing that row finishes first, as with SQLite's one writer.
        $sql = (string) preg_replace('/(SELECT (?:sealed_at|status) FROM \w+ WHERE id = (?:NEW|OLD)\.`\w+`)\)/', '$1 LOCK IN SHARE MODE)', $sql);
        if (preg_match('/\bGLOB\b|\|\||"/', $sql) === 1) {
            throw new InvalidArgumentException('This condition cannot be written for MariaDB: '.mb_substr($sql, 0, 200));
        }

        return $sql;
    }

    private static function same(string $a, string $b): string
    {
        return "BINARY {$a} <=> BINARY {$b}";
    }
}

<?php

/*
 * Copies every row of a SQLite database into an empty MariaDB (or MySQL) database whose tables were already made by `php artisan migrate`, then
 * compares the two. The SQLite file is opened read-only and is never changed.
 *
 *   SOURCE=/path/database.sqlite DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=name DB_USERNAME=user DB_PASSWORD=... \
 *       php scripts/database/copy-sqlite-to-mariadb.php [--verify]
 *
 * --verify compares only. The exit code is 0 only when every table has the same rows with the same values and no reference points nowhere. Table
 * names and counts are printed, never a value: the rows can be personal.
 *
 * Left behind on purpose: the cache and its locks. The target must be empty, except for the rows the migrations put there themselves, which make way
 * for the ones from the source: a table with other rows stops the copy before anything is written.
 *
 * The books refuse a line for an entry that is already posted, and much more. Rows that were accepted once are not asked again: the rules are taken
 * off for the copy, put back as they were, also when the copy stops, and compared with what was there. Without its rules a target is refused.
 */

use Pdo\Mysql;

const LEFT_BEHIND = ['cache', 'cache_locks'];
const FILLED_BY_MIGRATIONS = ['migrations', 'currencies', 'tax_holidays', 'journal_balance_ok'];
const BATCH = 200;

function stop(string $message): never
{
    global $putBack;
    if ($putBack !== null) {
        $putBack();
    }
    fwrite(STDERR, "STOPPED: {$message}\n");
    exit(1);
}

function quoted(string $name): string
{
    return '`'.str_replace('`', '``', $name).'`';
}

/** Every rule of the database, by name, with all that makes it what it is. @return array<string, string> */
function rules(PDO $db): array
{
    $rules = [];
    foreach ($db->query('select trigger_name n, event_object_table t, action_timing w, event_manipulation e, action_statement s, sql_mode m, definer d from information_schema.triggers where trigger_schema = database()') as $row) {
        $rules[$row['n']] = implode("\0", [$row['t'], $row['w'], $row['e'], $row['s'], $row['m'], $row['d']]);
    }
    ksort($rules);

    return $rules;
}

/** One value written the same way whichever database it came from. */
function normal(mixed $value, string $type): ?string
{
    if ($value === null) {
        return null;
    }
    if (preg_match('/^(decimal|float|double)/', $type)) {
        return rtrim(rtrim(sprintf('%.10F', (float) $value), '0'), '.');
    }
    if (preg_match('/^(datetime|timestamp)/', $type)) {
        // SQLite keeps what it was given, so a date can arrive with or without a time.
        return (new DateTimeImmutable((string) $value, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    if ($type === 'date') {
        // Laravel gives SQLite a date with midnight behind it; MariaDB keeps the day. A real time behind it would be lost, so that counts as different.
        return preg_replace('/[ T]00:00(:00(\.0+)?)?$/', '', (string) $value);
    }

    return (string) $value;
}

$putBack = null;
$source = (string) getenv('SOURCE');
is_file($source) || stop('SOURCE is not a file');
$lite = new PDO('sqlite:'.$source, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
$name = (string) getenv('DB_DATABASE');
$maria = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST') ?: '127.0.0.1', getenv('DB_PORT') ?: '3306', $name),
    (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
// Strict, so that a value that does not fit stops the copy instead of being cut. UTC, as the application writes it.
$maria->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_VALUE_ON_ZERO', time_zone = '+00:00'");
$lite->exec('BEGIN');

$inSource = $lite->query("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name")->fetchAll(PDO::FETCH_COLUMN);
$columns = [];
$listed = $maria->prepare('select table_name t, column_name c, column_type y, extra e from information_schema.columns where table_schema = ? order by table_name, ordinal_position');
$listed->execute([$name]);
foreach ($listed as $row) {
    $columns[$row['t']][$row['c']] = ['type' => strtolower($row['y']), 'made' => str_contains(strtolower($row['e']), 'generated')];
}
$tables = array_values(array_diff($inSource, LEFT_BEHIND));
($missing = array_diff($tables, array_keys($columns))) === [] || stop('not in the target: '.implode(', ', $missing));

$shared = [];
foreach ($tables as $table) {
    $from = array_column($lite->query('pragma table_xinfo('.$lite->quote($table).')')->fetchAll(PDO::FETCH_ASSOC), 'hidden', 'name');
    $kept = array_keys(array_filter($from, fn ($hidden) => (int) $hidden === 0));
    ($lost = array_diff($kept, array_keys($columns[$table]))) === [] || stop("{$table}: columns not in the target: ".implode(', ', $lost));
    $shared[$table] = array_values(array_filter($kept, fn (string $column) => ! $columns[$table][$column]['made']));
}

if (! in_array('--verify', $argv, true)) {
    foreach ($tables as $table) {
        if (! in_array($table, FILLED_BY_MIGRATIONS, true) && (int) $maria->query('select count(*) from '.quoted($table))->fetchColumn() > 0) {
            stop("{$table} in the target already has rows");
        }
    }
    $rules = rules($maria);
    count($rules) >= 100 || stop('the target has only '.count($rules).' of its rules: make it again with php artisan migrate');
    $again = [];
    foreach (array_keys($rules) as $rule) {
        $again[$rule] = $maria->query('show create trigger '.quoted($rule))->fetch(PDO::FETCH_ASSOC);
    }
    $putBack = function () use ($maria, $again, $rules, &$putBack): void {
        $putBack = null;
        if ($maria->inTransaction()) {
            $maria->rollBack();
        }
        $mode = $maria->query('select @@session.sql_mode')->fetchColumn();
        $there = rules($maria);
        foreach ($again as $rule => $made) {
            if (! isset($there[$rule])) {
                $maria->exec('SET SESSION sql_mode = '.$maria->quote($made['sql_mode']));
                $maria->exec($made['SQL Original Statement']);
            }
        }
        $maria->exec('SET SESSION sql_mode = '.$maria->quote((string) $mode));
        rules($maria) === $rules || stop('the rules of the target are not what they were: make it again with php artisan migrate');
        echo count($rules)." rules are back in force\n";
    };
    foreach (array_keys($rules) as $rule) {
        $maria->exec('drop trigger '.quoted($rule));
    }
    // The order of the tables does not matter while the checks are off. References are checked for every row afterwards.
    $maria->exec('SET SESSION foreign_key_checks = 0');
    $maria->beginTransaction();
    foreach (FILLED_BY_MIGRATIONS as $table) {
        $maria->exec('delete from '.quoted($table));
    }
    foreach ($tables as $table) {
        $names = $shared[$table];
        $rows = $lite->query('select '.implode(', ', array_map('quoted', $names)).' from '.quoted($table));
        $rows->setFetchMode(PDO::FETCH_NUM);
        $into = 'insert into '.quoted($table).' ('.implode(', ', array_map('quoted', $names)).') values ';
        $one = '('.implode(', ', array_fill(0, count($names), '?')).')';
        // One statement holds at most 65,535 values.
        $size = max(1, min(BATCH, intdiv(60000, count($names))));
        $batch = [];
        $write = function () use (&$batch, $maria, $into, $one, $table): void {
            if ($batch === []) {
                return;
            }
            try {
                $maria->prepare($into.implode(', ', array_fill(0, count($batch), $one)))->execute(array_merge(...$batch));
            } catch (PDOException $e) {
                // The database's own message can quote a value.
                stop("{$table}: the target refused a row (".($e->errorInfo[1] ?? 'unknown').', '.preg_replace("/'[^']*'/", "'...'", (string) ($e->errorInfo[2] ?? '')).')');
            }
            $batch = [];
        };
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) >= $size) {
                $write();
            }
        }
        $write();
    }
    $maria->commit();
    $maria->exec('SET SESSION foreign_key_checks = 1');
    $putBack();
}

// One row at a time from here: the audit log alone would not fit in the memory a script may use.
$maria->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);
$wrong = [];
$total = 0;
foreach ($tables as $table) {
    $digest = function (PDO $db) use ($table, $shared, $columns): array {
        $rows = $db->query('select '.implode(', ', array_map('quoted', $shared[$table])).' from '.quoted($table));
        $rows->setFetchMode(PDO::FETCH_NUM);
        $marks = [];
        foreach ($rows as $row) {
            foreach ($row as $i => $value) {
                $row[$i] = normal($value, $columns[$table][$shared[$table][$i]]['type']);
            }
            $marks[] = hash('sha256', serialize($row), true);
        }
        // Rows in any order: sort their marks.
        sort($marks, SORT_STRING);

        return [count($marks), hash('sha256', implode('', $marks))];
    };
    [$there, $a] = $digest($lite);
    [$here, $b] = $digest($maria);
    $total += $here;
    if ($there !== $here || $a !== $b) {
        $wrong[] = $table;
        echo "DIFFERENT {$table}: {$there} rows in SQLite, {$here} in the target\n";
    } elseif ($here > 0) {
        echo "same      {$table}: {$here}\n";
    }
}

$maria->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, true);
$keys = $maria->prepare('select constraint_name k, table_name t, column_name c, referenced_table_name rt, referenced_column_name rc from information_schema.key_column_usage where table_schema = ? and referenced_table_name is not null order by table_name, constraint_name, ordinal_position');
$keys->execute([$name]);
$references = [];
foreach ($keys as $key) {
    $references[$key['t'].'.'.$key['k']][] = $key;
}
foreach ($references as $label => $parts) {
    $on = implode(' and ', array_map(fn (array $p) => 'p.'.quoted($p['rc']).' = c.'.quoted($p['c']), $parts));
    $set = implode(' and ', array_map(fn (array $p) => 'c.'.quoted($p['c']).' is not null', $parts));
    $lost = (int) $maria->query('select count(*) from '.quoted($parts[0]['t']).' c where '.$set.' and not exists (select 1 from '.quoted($parts[0]['rt']).' p where '.$on.')')->fetchColumn();
    if ($lost > 0) {
        $wrong[] = $label;
        echo "LOST      {$label}: {$lost} rows point nowhere\n";
    }
}

echo count($tables).' tables, '.$total.' rows, '.count($references)." references checked\n";
$wrong === [] || stop(count($wrong).' differences');
echo "THE SAME\n";

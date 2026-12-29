<?php

/*
 * Would every row of a SQLite database fit MariaDB's stricter rules? Reads only, and prints names and counts, never a value.
 *
 *   php scripts/database/check-sqlite-fits.php <database.sqlite> < rules.tsv
 *
 * rules.tsv comes from the MariaDB rehearsal (mariadb.yml, "The rules of the tables"). The exit code is 0 only when every row fits.
 */

$db = new PDO('sqlite:'.$argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
$db->exec('PRAGMA query_only = ON');

$columns = $json = $unique = [];
foreach (file('php://stdin', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
    $f = explode("\t", $line);
    if (($f[0] ?? '') !== 'RULE') {
        continue;
    }
    match ($f[1]) {
        'column' => $columns[$f[2]][$f[3]] = ['type' => strtolower($f[4]), 'null' => $f[5] === 'YES', 'exact' => str_ends_with($f[6] ?? '', '_bin')],
        'json' => $json[$f[2]][$f[3]] = true,
        'unique' => $unique[$f[2]][$f[3]] = explode(',', $f[4]),
        default => null,
    };
}
if ($columns === [] || $unique === []) {
    fwrite(STDERR, "No rules were given.\n");
    exit(2);
}

// Close to utf8mb4_unicode_ci: capitals, accents and spaces at the end make no difference.
$collator = class_exists(Collator::class) ? new Collator('root') : null;
$collator?->setStrength(Collator::PRIMARY);
$same = fn (mixed $v): string => is_string($v) ? ($collator ? bin2hex((string) $collator->getSortKey(rtrim($v, ' '))) : mb_strtolower(rtrim($v, ' '))) : (string) $v;

$whole = ['tinyint' => 127, 'smallint' => 32767, 'mediumint' => 8388607, 'int' => 2147483647, 'bigint' => PHP_INT_MAX];
$bytes = ['tinytext' => 255, 'text' => 65535, 'mediumtext' => 16777215, 'longtext' => 4294967295];

$problem = function (mixed $v, array $rule, bool $isJson) use ($whole, $bytes): ?string {
    if ($v === null) {
        return $rule['null'] ? null : 'empty where a value is required';
    }
    preg_match('/^(\w+)(?:\((\d+)(?:,(\d+))?\))?( unsigned)?/', $rule['type'], $t);
    [$kind, $size] = [$t[1], (int) ($t[2] ?? 0)];
    if (isset($whole[$kind])) {
        $max = isset($t[4]) && $kind !== 'bigint' ? $whole[$kind] * 2 + 1 : $whole[$kind];
        $min = isset($t[4]) ? 0 : -$whole[$kind] - 1;

        return ! is_numeric($v) || (float) $v !== floor((float) $v) ? 'not a whole number' : ((float) $v > $max || (float) $v < $min ? 'number out of range' : null);
    }
    if (in_array($kind, ['decimal', 'double', 'float'], true)) {
        if ($kind === 'decimal' && is_numeric($v) && abs((float) $v - round((float) $v, (int) ($t[3] ?? 0))) > 1e-7) {
            return 'more decimals than the column keeps';
        }

        return ! is_numeric($v) ? 'not a number' : ($kind === 'decimal' && abs((float) $v) >= 10 ** ($size - (int) ($t[3] ?? 0)) ? 'number out of range' : null);
    }
    if (in_array($kind, ['timestamp', 'datetime', 'date'], true)) {
        $d = preg_match('/^\d{4}-\d\d-\d\d([ T]\d\d:\d\d(:\d\d(\.\d+)?)?)?$/', (string) $v) === 1 ? date_create_immutable((string) $v, new DateTimeZone('UTC')) : false;
        if ($d === false || $d->format('Y-m-d') !== substr((string) $v, 0, 10)) {
            return 'not a date MariaDB takes';
        }

        if ($kind === 'date' && preg_match('/[ T](?!00:00(:00(\.0+)?)?$)/', (string) $v) === 1) {
            return 'a time in a column that keeps the day only';
        }

        return $kind === 'timestamp' && ($d->getTimestamp() < 1 || $d->getTimestamp() > 2147483647) ? 'date outside 1970 to 2038' : null;
    }
    $v = (string) $v;
    if (! mb_check_encoding($v, 'UTF-8')) {
        return 'text that is not valid UTF-8';
    }
    if ($kind === 'enum') {
        preg_match_all("/'((?:[^']|'')*)'/", $rule['type'], $allowed);

        return in_array($v, array_map(fn (string $word): string => str_replace("''", "'", $word), $allowed[1]), true) ? null : 'not one of the allowed words';
    }
    if ($isJson && json_decode($v) === null && json_last_error() !== JSON_ERROR_NONE) {
        return 'damaged JSON';
    }

    return ($kind === 'varchar' || $kind === 'char') && mb_strlen($v) > $size || isset($bytes[$kind]) && strlen($v) > $bytes[$kind] ? 'too long' : null;
};

$live = $db->query("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
$found = [];
$rows = $values = 0;
foreach ($live as $table) {
    if (! isset($columns[$table])) {
        $found["{$table}: a table MariaDB does not have"] = 1;

        continue;
    }
    $seen = [];
    foreach ($db->query('select * from "'.$table.'"', PDO::FETCH_ASSOC) as $row) {
        $rows++;
        foreach ($row as $name => $value) {
            $values++;
            $what = isset($columns[$table][$name]) ? $problem($value, $columns[$table][$name], isset($json[$table][$name])) : 'a column MariaDB does not have';
            if ($what !== null) {
                $found["{$table}.{$name}: {$what}"] = ($found["{$table}.{$name}: {$what}"] ?? 0) + 1;
            }
        }
        foreach ($unique[$table] ?? [] as $index => $names) {
            $key = array_map(fn (string $n): mixed => ($columns[$table][$n]['exact'] ?? false) && isset($row[$n]) ? rtrim((string) $row[$n], ' ') : (isset($row[$n]) ? $same($row[$n]) : null), $names);
            if (in_array(null, $key, true)) {
                continue; // several empty values are allowed in a unique index
            }
            $key = implode("\0", $key);
            if (isset($seen[$index][$key])) {
                $label = "{$table}.".implode('+', $names).': the same as another row but for capitals, accents or spaces';
                $found[$label] = ($found[$label] ?? 0) + 1;
            }
            $seen[$index][$key] = true;
        }
    }
}
foreach ($db->query('pragma foreign_key_check', PDO::FETCH_ASSOC) as $lost) {
    $label = "{$lost['table']}: points at a missing row of {$lost['parent']}";
    $found[$label] = ($found[$label] ?? 0) + 1;
}
$integrity = $db->query('pragma integrity_check')->fetchColumn();

echo count($live).' tables, '.$rows.' rows, '.$values.' values read; file check: '.$integrity.'; comparison by '.($collator ? 'collation' : 'small letters only')."\n";
foreach ($found as $label => $count) {
    echo "DOES NOT FIT  {$label}: {$count}\n";
}
echo $found === [] ? "EVERY ROW FITS\n" : count($found)." kinds of problem\n";
exit($found === [] && $integrity === 'ok' ? 0 : 1);

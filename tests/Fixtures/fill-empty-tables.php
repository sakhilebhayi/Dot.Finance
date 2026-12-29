<?php

/*
 * For the MariaDB rehearsal: puts made-up rows in every empty table of a SQLite database, so that copying is tried on every table and column.
 * Usage: php tests/Fixtures/fill-empty-tables.php <database.sqlite>. Never for a real database.
 */

// Columns that take certain words only.
$words = [];

$db = new PDO('sqlite:'.$argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
// The books would refuse made-up words. Their rules step aside and come back as they were.
$rules = $db->query("select name, sql from sqlite_master where type = 'trigger'")->fetchAll(PDO::FETCH_KEY_PAIR);
foreach (array_keys($rules) as $rule) {
    $db->exec("DROP TRIGGER \"{$rule}\"");
}
$tables = $db->query("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
$empty = array_filter($tables, fn (string $t): bool => (int) $db->query("select count(*) from \"$t\"")->fetchColumn() === 0);
$filled = 0;

for ($round = 0; $empty !== [] && $round < 20; $round++) {
    foreach ($empty as $k => $table) {
        $parents = $own = [];
        foreach ($db->query("pragma foreign_key_list(\"$table\")")->fetchAll(PDO::FETCH_ASSOC) as $key) {
            if ($key['table'] === $table && $key['from'] !== 'id') {
                $own[] = $key['from'];

                continue; // its own table: filled in below
            }
            $parents[$key['from']] = $db->query("select \"{$key['to']}\" from \"{$key['table']}\" limit 3")->fetchAll(PDO::FETCH_COLUMN);
        }
        if (in_array([], $parents, true)) {
            continue; // a table it points at has no rows yet
        }
        $columns = $db->query("pragma table_info(\"$table\")")->fetchAll(PDO::FETCH_ASSOC);
        for ($n = 1; $n <= 3; $n++) {
            $row = [];
            foreach ($columns as $c) {
                $type = strtolower($c['type']);
                $row[$c['name']] = match (true) {
                    isset($words["$table.{$c['name']}"]) => $words["$table.{$c['name']}"],
                    $type === 'date' => "2026-03-2{$n} 00:00:00",
                    in_array($c['name'], $own, true) => $n === 1 ? null : 1,
                    isset($parents[$c['name']]) => $parents[$c['name']][($n - 1) % count($parents[$c['name']])],
                    $n === 3 && ! $c['notnull'] && ! $c['pk'] => null,
                    str_contains($type, 'tinyint') => $n % 2,
                    str_contains($type, 'int') => $n,
                    str_contains($type, 'char') => "é{$n}😀",
                    str_contains($type, 'date') || str_contains($type, 'time') => "2026-03-29 01:3{$n}:59",
                    preg_match('/num|dec|float|double|real/', $type) === 1 => $n + 0.5,
                    default => json_encode(['n' => $n, 'text' => "It's \"quoted\" \\ and\nZoë 名前 😀", 'empty' => new stdClass], JSON_UNESCAPED_UNICODE),
                };
            }
            $names = implode(', ', array_map(fn (string $c): string => "\"$c\"", array_keys($row)));
            $filled += $db->prepare("insert or ignore into \"$table\" ($names) values (".implode(', ', array_fill(0, count($row), '?')).')')->execute(array_values($row)) ? 1 : 0;
        }
        unset($empty[$k]);
    }
}
array_walk($rules, fn (string $sql) => $db->exec($sql));
$left = array_filter($tables, fn (string $t): bool => (int) $db->query("select count(*) from \"$t\"")->fetchColumn() === 0);
echo count($tables).' tables, '.count($left).' still empty'.($left ? ': '.implode(', ', $left) : '')."\n";
exit($left === [] ? 0 : 1);

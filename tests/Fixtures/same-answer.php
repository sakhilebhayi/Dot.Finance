<?php

/*
 * Whether the application gave the same answer from both databases: php tests/Fixtures/same-answer.php <before.json> <after.json>
 * The order of the names in a row does not matter (MariaDB puts a later column where the migration asks, SQLite at the end); every value and its
 * type do, but for the old accounts.balance, which nothing reads any more and MariaDB writes as 0.00. Says where the first differences are, and fails.
 */

[$before, $after] = array_map(fn (string $file): mixed => json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR), [$argv[1], $argv[2]]);
$values = 0;
$found = [];
$compare = function (mixed $a, mixed $b, string $at) use (&$compare, &$values, &$found): void {
    if (is_array($a) && is_array($b)) {
        foreach (array_keys($a + $b) as $key) {
            if (! array_key_exists($key, $a) || ! array_key_exists($key, $b)) {
                $found[] = "{$at}.{$key}: only ".(array_key_exists($key, $a) ? 'before' : 'after');
            } else {
                $compare($a[$key], $b[$key], "{$at}.{$key}");
            }
        }

        return;
    }
    $values++;
    if (str_ends_with($at, '.balance') && str_contains($at, 'Models\Account.') && is_numeric($a) && is_numeric($b) && (float) $a === (float) $b) {
        return;
    }
    if ($a !== $b) {
        $found[] = $at.': '.mb_substr(json_encode($a), 0, 90).' became '.mb_substr(json_encode($b), 0, 90);
    }
};
$compare($before, $after, 'answer');
echo $found === [] ? "THE SAME ANSWER: {$values} values\n" : count($found)." differences\n".implode("\n", array_slice($found, 0, 15))."\n";
exit($found === [] && $values > 0 ? 0 : 1);

<?php

namespace App\Support\Database;

use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A copy of a MariaDB or MySQL database as compressed SQL, made with the server's own dump tool. It is read inside one transaction, so it is one
 * moment of the database, nobody has to stop working, and no table is locked.
 *
 * Restore: gunzip -c finance-<date>.sql.gz | mariadb <database>
 */
final class MariaDbDump
{
    /** The dump tool writes this as its very last line, and only when it finished. */
    private const FINISHED = '-- Dump completed';

    /**
     * Writes the copy to $target, which must not exist yet.
     *
     * @param  array<string, mixed>  $connection  a connection from config/database.php
     *
     * @throws RuntimeException when the copy could not be made; whatever was written is then not a backup
     */
    public static function write(array $connection, string $target, ?string $tool = null): void
    {
        $tool ??= (new ExecutableFinder)->find('mariadb-dump') ?? (new ExecutableFinder)->find('mysqldump');
        if ($tool === null) {
            throw new RuntimeException('neither mariadb-dump nor mysqldump is installed');
        }

        // The password goes through a file only this user can read: on the command line every user of the host could see it.
        $options = self::privateFile($target.'.cnf');
        $out = self::privateFile($target);
        $gzip = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        try {
            file_put_contents($options, self::clientOptions($connection));
            $process = new Process([
                $tool, '--defaults-extra-file='.$options, '--single-transaction', '--quick', '--routines', '--triggers', '--hex-blob', '--no-tablespaces',
                '--default-character-set=utf8mb4', (string) $connection['database'],
            ], timeout: 1800);
            $errors = '';
            $handle = fopen($target, 'wb');
            $write = function (string $bytes) use ($handle): void {
                if (fwrite($handle, $bytes) !== strlen($bytes)) {
                    throw new RuntimeException('the disk did not take the whole copy');
                }
            };
            $process->disableOutput();
            $process->run(function (string $type, string $bytes) use ($gzip, $write, &$errors): void {
                if ($type === Process::ERR) {
                    $errors = mb_substr($errors.$bytes, 0, 2000);

                    return;
                }
                $write((string) deflate_add($gzip, $bytes, ZLIB_NO_FLUSH));
            });
            $write((string) deflate_add($gzip, '', ZLIB_FINISH));
            fclose($handle);
            if (! $process->isSuccessful()) {
                throw new RuntimeException('the dump tool stopped with code '.$process->getExitCode().': '.trim($errors));
            }
        } finally {
            @unlink($options);
        }
    }

    /**
     * What is wrong with a copy, or null when it is whole: it unpacks to the end, the tool finished, and every table is in it.
     *
     * @param  list<string>  $tables
     */
    public static function problem(string $file, array $tables): ?string
    {
        $handle = @gzopen($file, 'rb');
        if ($handle === false) {
            return 'it cannot be opened';
        }
        $missing = array_flip($tables);
        $last = '';
        while (! gzeof($handle)) {
            $line = @gzgets($handle);
            if ($line === false) {
                break;
            }
            if (preg_match('/^CREATE TABLE `(.+)` \($/', rtrim($line), $match) === 1) {
                unset($missing[$match[1]]);
            }
            $last = trim($line) !== '' ? $line : $last;
        }
        gzclose($handle);

        if (! str_starts_with($last, self::FINISHED)) {
            return 'it stops before the end';
        }

        return $missing === [] ? null : 'it lacks '.implode(', ', array_keys($missing));
    }

    /** @param array<string, mixed> $connection */
    private static function clientOptions(array $connection): string
    {
        $lines = ['[client]'];
        $names = ['host' => 'host', 'port' => 'port', 'unix_socket' => 'socket', 'username' => 'user', 'password' => 'password'];
        foreach ($names as $from => $to) {
            $value = (string) ($connection[$from] ?? '');
            if ($value !== '') {
                $lines[] = $to.'="'.addcslashes($value, "\\\"\n\r\t").'"';
            }
        }

        return implode("\n", $lines)."\n";
    }

    private static function privateFile(string $path): string
    {
        $before = umask(0077);
        try {
            if (file_put_contents($path, '') === false) {
                throw new RuntimeException("cannot write {$path}");
            }
        } finally {
            umask($before);
        }

        return $path;
    }
}

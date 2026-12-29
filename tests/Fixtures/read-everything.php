<?php

/*
 * For the MariaDB rehearsal: every row of every model, as the application reads it, as JSON. Run once on each database and compare with same-answer.php.
 * A value the application cannot read (a made-up word, or text that was never encrypted) is given as it is stored.
 */

use App\Models\Accounting\JournalEntry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
app()->isProduction() && exit('never in production');

$answer = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Models'), FilesystemIterator::SKIP_DOTS)) as $file) {
    $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen(app_path('Models')) + 1));
    if ($file->getExtension() !== 'php' || ! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
        continue;
    }
    $model = new $class;
    $rows = $model->newQueryWithoutScopes()->get()->sortBy(fn (Model $row): string => json_encode($row->getKeyName() ? $row->getKey() : $row->getRawOriginal()), SORT_NATURAL)->values();
    foreach ($rows as $n => $row) {
        foreach (array_keys($row->getAttributes()) as $name) {
            try {
                $answer[$class][$n][$name] = json_decode((string) json_encode($row->getAttribute($name), JSON_THROW_ON_ERROR), true);
            } catch (Throwable) {
                $answer[$class][$n][$name] = ['as stored', $row->getRawOriginal($name)];
            }
        }
    }
}
$answer['money'] = DB::table('journal_lines')->selectRaw('gl_account_id, sum(debit_cents) as debit, sum(credit_cents) as credit')->groupBy('gl_account_id')->orderBy('gl_account_id')->get()->map(fn ($r) => array_map(intval(...), (array) $r))->all();
fwrite(STDERR, count($answer).' kinds of record, '.count($answer[JournalEntry::class] ?? [])." journal entries\n");
echo json_encode($answer, JSON_THROW_ON_ERROR);

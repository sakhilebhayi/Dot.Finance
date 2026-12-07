<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where an import batch came from in another Dot platform (R-81): a workbook in Dot.Sheet, the sheet that was read,
 * and a checksum of what was read. A reference, never a copy. Look it up through a transaction's import_batch_id.
 */
class ImportSource extends Model
{
    protected $fillable = ['import_batch_id', 'platform', 'record_type', 'record_uuid', 'label', 'part', 'checksum', 'read_at', 'imported_by'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    public function platformLabel(): string
    {
        return (string) (config("ecosystem.platforms.{$this->platform}.name") ?: 'Dot.'.ucfirst($this->platform));
    }
}

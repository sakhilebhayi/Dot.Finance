<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R-81 Phase 2c: where an import came from, when it came from another Dot platform rather than an uploaded file.
 * One row per import batch: the workbook in Dot.Sheet (its uuid and name, never its content), the sheet that was
 * read, a sha-256 of exactly what was read and when. Every transaction of the batch points here through its
 * import_batch_id, so a ledger entry can be traced to its source. Reached only through a transaction the person can
 * already see, so it carries no owner of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_sources', function (Blueprint $table) {
            $table->id();
            $table->uuid('import_batch_id')->unique();
            $table->string('platform', 32);
            $table->string('record_type', 40);
            $table->string('record_uuid', 64);
            $table->string('label', 255);
            $table->string('part', 255)->nullable();
            $table->string('checksum', 64);
            $table->timestamp('read_at');
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['platform', 'record_type', 'record_uuid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_sources');
    }
};

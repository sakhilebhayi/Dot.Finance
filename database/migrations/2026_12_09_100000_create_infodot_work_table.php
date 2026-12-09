<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work contract 0.4 (knowledge to execution Phase 3): a step of a business process in InfoDot that is done here. The
 * step asks the person it is given to for an expense claim, a sales invoice or a supplier bill; the document they save
 * from the step's link is tied to it. The source is unique, so a step sent twice is one request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('infodot_work', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('source', 120)->unique();
            $table->string('kind', 32);
            $table->string('title', 200);
            $table->foreignId('assignee_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('document_id')->nullable();
            $table->date('due_on')->nullable();
            $table->string('link', 500)->nullable();
            $table->string('context', 255)->nullable();
            $table->timestamps();
            $table->index(['kind', 'document_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('infodot_work');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The changes InfoDot has told this platform about (Dot Connect). Ids and order only, so a repeat or an out-of-date
 * change is recognised; the content of a change is not kept here.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dotconnect_events')) {
            return;
        }

        Schema::create('dotconnect_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('type', 60);
            $table->char('stream', 64);
            $table->unsignedBigInteger('sequence');
            $table->boolean('applied')->default(true);
            $table->timestamp('received_at');

            $table->index(['stream', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dotconnect_events');
    }
};

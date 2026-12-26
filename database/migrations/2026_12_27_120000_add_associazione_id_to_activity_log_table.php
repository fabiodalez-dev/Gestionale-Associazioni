<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Associazione di ogni riga del registro modifiche (#215): si scrive con la
 * riga. Quelle vecchie restano vuote e si ricavano dall'elemento, perché
 * riempirle qui sarebbe lento sui registri lunghi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_log', function (Blueprint $table): void {
            $table->uuid('associazione_id')->nullable();
            $table->index(['associazione_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('activity_log', function (Blueprint $table): void {
            $table->dropIndex(['associazione_id', 'created_at']);
            $table->dropColumn('associazione_id');
        });
    }
};

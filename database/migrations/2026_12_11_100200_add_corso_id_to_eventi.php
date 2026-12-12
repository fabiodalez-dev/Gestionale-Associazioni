<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lezioni dei corsi (modalità ASD/SSD, issue #83): un evento con corso_id
 * è una lezione. Eliminando il corso le lezioni restano eventi normali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eventi', function (Blueprint $table) {
            $table->uuid('corso_id')->nullable()->after('progetto_id')->index();
            $table->foreign('corso_id')->references('id')->on('corsi')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('eventi', function (Blueprint $table) {
            $table->dropForeign(['corso_id']);
            $table->dropIndex(['corso_id']);
            $table->dropColumn('corso_id');
        });
    }
};

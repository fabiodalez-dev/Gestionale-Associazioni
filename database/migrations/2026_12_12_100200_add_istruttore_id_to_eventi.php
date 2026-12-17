<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Istruttore della lezione (modalità ASD/SSD, issue #83, fase 4). Vuoto =
 * tutti gli istruttori assegnati al corso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('eventi', function (Blueprint $table) {
            $table->uuid('istruttore_id')->nullable()->after('corso_id')->index();
            $table->foreign('istruttore_id')->references('id')->on('istruttori')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('eventi', function (Blueprint $table) {
            $table->dropForeign(['istruttore_id']);
            $table->dropIndex(['istruttore_id']);
            $table->dropColumn('istruttore_id');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Soci senza email: si raggiungono con le lettere su carta. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soci', function (Blueprint $table): void {
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Con soci senza email la colonna resta facoltativa: tornare indietro li perderebbe
        if (DB::table('soci')->whereNull('email')->exists()) {
            return;
        }
        Schema::table('soci', function (Blueprint $table): void {
            $table->string('email')->nullable(false)->change();
        });
    }
};

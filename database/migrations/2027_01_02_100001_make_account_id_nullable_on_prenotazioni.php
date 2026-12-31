<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La segreteria prenota anche per chi non ha un account (#404): la
 * prenotazione è legata al socio (socio_tutelato_id) e account_id resta vuoto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prenotazioni', function (Blueprint $table): void {
            $table->uuid('account_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('prenotazioni')->whereNull('account_id')->exists()) {
            throw new RuntimeException('Ci sono prenotazioni fatte dalla segreteria per chi non ha un account: la colonna non può tornare obbligatoria.');
        }
        Schema::table('prenotazioni', function (Blueprint $table): void {
            $table->uuid('account_id')->nullable(false)->change();
        });
    }
};

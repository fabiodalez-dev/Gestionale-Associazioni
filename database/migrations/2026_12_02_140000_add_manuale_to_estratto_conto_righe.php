<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estratto conto del socio (issue #61): distingue lo storno manuale di un
 * operatore (quota condonata, rimborso di una prenotazione) da quello
 * automatico della sincronizzazione, perché la sincronizzazione successiva
 * non registri di nuovo la riga stornata a mano. Le righe esistenti restano
 * automatiche: gli storni manuali registrati prima non sono riconoscibili.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('estratto_conto_righe', function (Blueprint $table) {
            $table->boolean('manuale')->default(false)->after('storno_di_id');
        });
    }

    public function down(): void
    {
        Schema::table('estratto_conto_righe', function (Blueprint $table) {
            $table->dropColumn('manuale');
        });
    }
};

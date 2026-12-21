<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Import soci a blocchi (#57): un'importazione può restare "in corso" su
 * più richieste. Servono il file parcheggiato (percorso e formato), la
 * mappatura delle colonne, la prossima riga da leggere, il totale stimato
 * per la barra di avanzamento e lo stato che deve sopravvivere fra un
 * blocco e l'altro (soci già toccati dall'import, numeri socio scritti nel
 * file) per controllare i doppioni come in un import unico.
 *
 * Le importazioni già registrate sono tutte concluse: default "completata".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('importazioni', function (Blueprint $table) {
            $table->string('stato', 20)->default('completata')->after('tipo');
            $table->string('percorso_file')->nullable()->after('nome_file');
            $table->string('formato_file', 10)->nullable()->after('percorso_file');
            $table->json('mappatura')->nullable()->after('intestazioni');
            $table->unsignedInteger('riga_successiva')->default(0)->after('mappatura');
            $table->unsignedInteger('righe_totali')->nullable()->after('riga_successiva');
            $table->longText('stato_blocchi')->nullable()->after('righe_totali');

            $table->index(['stato', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('importazioni', function (Blueprint $table) {
            $table->dropIndex(['stato', 'updated_at']);
            $table->dropColumn(['stato', 'percorso_file', 'formato_file', 'mappatura', 'riga_successiva', 'righe_totali', 'stato_blocchi']);
        });
    }
};

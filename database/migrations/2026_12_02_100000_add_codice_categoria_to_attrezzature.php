<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Codice inventario e categoria delle attrezzature (issue #64 e #65).
 *
 * - codice_inventario: unico per associazione, nullable; le righe esistenti
 *   ricevono un progressivo per associazione nel formato ATT-000001, in
 *   ordine di creazione. Le nuove attrezzature lo ricevono in automatico
 *   (CodiceAttrezzatura::assegna) se non viene inserito a mano.
 * - categoria: testo libero facoltativo, indicizzato per i filtri delle
 *   revisioni inventariali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attrezzature', function (Blueprint $table) {
            $table->string('codice_inventario', 40)->nullable()->after('associazione_id');
            $table->string('categoria', 100)->nullable()->after('nome');

            $table->unique(['associazione_id', 'codice_inventario'], 'uq_attrezzature_codice_inventario');
            $table->index(['associazione_id', 'categoria'], 'idx_attrezzature_categoria');
        });

        $associazioni = DB::table('attrezzature')
            ->select('associazione_id')
            ->distinct()
            ->pluck('associazione_id');

        foreach ($associazioni as $associazioneId) {
            $progressivo = 0;
            DB::table('attrezzature')
                ->where('associazione_id', $associazioneId)
                ->whereNull('codice_inventario')
                ->orderBy('created_at')
                ->orderBy('id')
                ->select(['id'])
                ->get()
                ->each(function (object $riga) use (&$progressivo): void {
                    $progressivo++;
                    DB::table('attrezzature')
                        ->where('id', $riga->id)
                        ->update(['codice_inventario' => 'ATT-'.str_pad((string) $progressivo, 6, '0', STR_PAD_LEFT)]);
                });
        }
    }

    public function down(): void
    {
        Schema::table('attrezzature', function (Blueprint $table) {
            $table->dropUnique('uq_attrezzature_codice_inventario');
            $table->dropIndex('idx_attrezzature_categoria');
            $table->dropColumn(['codice_inventario', 'categoria']);
        });
    }
};

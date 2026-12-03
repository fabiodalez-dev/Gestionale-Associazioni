<?php

use App\Support\Telefono;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ricerca dei soci per telefono (issue #73): la colonna tiene la forma
 * canonica del numero (solo cifre, senza prefisso 39/0039), così
 * '333 12 34 567', '+393331234567' e '3331234567' trovano lo stesso socio.
 * Indice per associazione, come le altre chiavi di ricerca dei soci.
 * Il backfill normalizza i numeri già presenti; poi la colonna la tiene
 * aggiornata il saving del modello Socio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('soci', function (Blueprint $table): void {
            $table->string('telefono_normalizzato', 20)->nullable()->after('telefono');
            $table->index(['associazione_id', 'telefono_normalizzato']);
        });

        DB::table('soci')
            ->whereNotNull('telefono')
            ->where('telefono', '!=', '')
            ->select(['id', 'telefono'])
            ->orderBy('id')
            ->chunk(500, function ($soci): void {
                foreach ($soci as $socio) {
                    DB::table('soci')
                        ->where('id', $socio->id)
                        ->update(['telefono_normalizzato' => Telefono::normalizza((string) $socio->telefono)]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('soci', function (Blueprint $table): void {
            $table->dropIndex(['associazione_id', 'telefono_normalizzato']);
            $table->dropColumn('telefono_normalizzato');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Natura fiscale delle entrate e delle uscite (modalità ASD/SSD, issue #83,
 * fase 6): istituzionale o commerciale. Le categorie di prima nota e i
 * corsi nascono istituzionali; movimenti, piani e quote restano vuoti e
 * seguono la categoria, il corso o (per le quote associative) l'attività
 * istituzionale. L'aliquota IVA della quota è facoltativa: vuota vale
 * quella predefinita delle impostazioni fiscali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categorie_movimento', function (Blueprint $table) {
            $table->string('natura', 15)->default('istituzionale')->after('tipo');
        });

        Schema::table('movimenti', function (Blueprint $table) {
            $table->string('natura', 15)->nullable()->after('categoria_id');
        });

        Schema::table('corsi', function (Blueprint $table) {
            $table->string('natura', 15)->default('istituzionale')->after('certificato_richiesto');
        });

        Schema::table('piani_abbonamento', function (Blueprint $table) {
            $table->string('natura', 15)->nullable()->after('prezzo');
        });

        Schema::table('quote', function (Blueprint $table) {
            $table->string('natura', 15)->nullable()->after('riferimento_id');
            $table->decimal('aliquota_iva', 5, 2)->nullable()->after('natura');
        });
    }

    public function down(): void
    {
        Schema::table('quote', function (Blueprint $table) {
            $table->dropColumn(['natura', 'aliquota_iva']);
        });

        foreach (['piani_abbonamento', 'corsi', 'movimenti', 'categorie_movimento'] as $tabella) {
            Schema::table($tabella, function (Blueprint $table) {
                $table->dropColumn('natura');
            });
        }
    }
};

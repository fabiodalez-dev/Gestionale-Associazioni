<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Numerazione delle ricevute con la stagione sportiva (modalità ASD/SSD,
 * issue #83, fase 9): con il tesseramento a stagione il numero segue
 * l'anno solare del pagamento (una quota 2026/27 pagata a marzo 2027 ha un
 * numero /2027), e la stagione della quota resta stampata come "anno di
 * riferimento" ("2026/27"). Vuota nelle ricevute esistenti e in quelle
 * senza stagione, che stampano l'anno come prima.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ricevute', function (Blueprint $table) {
            $table->string('anno_riferimento', 9)->nullable()->after('anno');
        });
    }

    public function down(): void
    {
        Schema::table('ricevute', function (Blueprint $table) {
            $table->dropColumn('anno_riferimento');
        });
    }
};

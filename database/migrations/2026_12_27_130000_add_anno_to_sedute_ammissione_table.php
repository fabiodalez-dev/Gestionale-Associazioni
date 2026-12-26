<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anno di quota e tessera scelto con la delibera (#268): resta quello anche se
 * gli esiti si applicano dopo l'inizio dell'anno nuovo. Vuoto nelle sedute
 * registrate prima: vale l'anno in corso, come allora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sedute_ammissione', function (Blueprint $table): void {
            $table->unsignedSmallInteger('anno_tesseramento')->nullable()->after('genera_quota');
            $table->date('quota_scadenza')->nullable()->after('anno_tesseramento');
        });
    }

    public function down(): void
    {
        Schema::table('sedute_ammissione', function (Blueprint $table): void {
            $table->dropColumn(['anno_tesseramento', 'quota_scadenza']);
        });
    }
};

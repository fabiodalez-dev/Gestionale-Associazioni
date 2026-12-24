<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('corsi', function (Blueprint $table): void {
            $table->boolean('sul_sito')->default(false);
            $table->boolean('iscrizioni_online')->default(false);
            $table->date('iscrizioni_dal')->nullable();
            $table->date('iscrizioni_al')->nullable();
            $table->boolean('iscrizioni_approvazione')->default(true);
            // Giorni per pagare la prima quota, poi il posto si libera; vuoto = nessun limite
            $table->unsignedTinyInteger('iscrizioni_giorni_pagamento')->nullable();
        });

        Schema::table('iscrizioni_corso', function (Blueprint $table): void {
            $table->boolean('online')->default(false);
            $table->dateTime('paga_entro')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('iscrizioni_corso', function (Blueprint $table): void {
            $table->dropIndex(['paga_entro']);
            $table->dropColumn(['online', 'paga_entro']);
        });
        Schema::table('corsi', fn (Blueprint $table) => $table->dropColumn(['sul_sito', 'iscrizioni_online', 'iscrizioni_dal', 'iscrizioni_al', 'iscrizioni_approvazione', 'iscrizioni_giorni_pagamento']));
    }
};

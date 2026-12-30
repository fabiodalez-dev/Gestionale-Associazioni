<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Copie archiviate di protocollo, libro soci e registro dei volontari: una riga per ogni PDF (#384). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registri_archiviati', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('tipo', 20);
            $table->unsignedSmallInteger('anno')->nullable();
            $table->uuid('lotto');
            $table->unsignedSmallInteger('parte')->default(1);
            $table->unsignedSmallInteger('parti')->default(1);
            $table->unsignedInteger('righe')->default(0);
            $table->char('contenuto', 64);
            $table->foreignUuid('archiviato_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->timestamps();
            $table->index(['associazione_id', 'tipo', 'anno'], 'idx_registri_archiviati_tipo');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registri_archiviati');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Prestiti chiesti dall'area soci: richiesta o posto in coda, e proroghe fatte dal socio. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('richieste_prestito', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('attrezzatura_id')->constrained('attrezzature')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->boolean('da_tutore')->default(false);
            $table->string('stato', 20)->default('attesa');
            $table->string('nota', 500)->nullable();
            $table->string('risposta', 500)->nullable();
            $table->dateTime('chiusa_il')->nullable();
            $table->foreignUuid('prestito_id')->nullable()->constrained('prestiti_attrezzature')->nullOnDelete();
            $table->timestamps();
            $table->index(['associazione_id', 'stato'], 'idx_richieste_prestito_stato');
        });
        Schema::table('prestiti_attrezzature', function (Blueprint $table): void {
            $table->unsignedTinyInteger('proroghe_socio')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('prestiti_attrezzature', fn (Blueprint $table) => $table->dropColumn('proroghe_socio'));
        Schema::dropIfExists('richieste_prestito');
    }
};

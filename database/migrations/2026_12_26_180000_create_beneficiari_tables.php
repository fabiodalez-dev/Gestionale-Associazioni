<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('beneficiari', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('codice', 20);
            $table->string('tipo', 20)->default('persona');
            $table->unsignedSmallInteger('componenti')->default(1);
            // Nome, recapito e note, cifrati
            $table->text('dati')->nullable();
            $table->date('informativa_il')->nullable();
            // Contenuto del QR della tessera per il ritiro
            $table->string('token', 64)->nullable();
            $table->date('chiuso_il')->nullable();
            $table->dateTime('ridotto_il')->nullable();
            $table->string('registrato_da')->nullable();
            $table->timestamps();
            $table->unique(['associazione_id', 'codice'], 'uniq_beneficiari_codice');
            $table->unique('token', 'uniq_beneficiari_token');
        });

        Schema::create('tipi_servizio', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 100);
            $table->string('unita', 30);
            $table->boolean('attivo')->default(true);
            $table->timestamps();
            $table->unique(['associazione_id', 'nome'], 'uniq_tipi_servizio_nome');
        });

        Schema::create('interventi', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('beneficiario_id')->constrained('beneficiari')->cascadeOnDelete();
            $table->foreignUuid('tipo_servizio_id')->constrained('tipi_servizio')->restrictOnDelete();
            $table->foreignUuid('progetto_id')->nullable()->constrained('progetti')->nullOnDelete();
            // Volontario che ha svolto il servizio
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            $table->date('data');
            $table->decimal('quantita', 8, 2)->default(1);
            $table->string('registrato_da')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'data'], 'idx_interventi_data');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interventi');
        Schema::dropIfExists('tipi_servizio');
        Schema::dropIfExists('beneficiari');
    }
};

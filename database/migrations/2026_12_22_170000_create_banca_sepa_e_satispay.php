<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estratto conto della banca, addebiti SEPA e Satispay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('righe_banca', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->date('data');
            $table->decimal('importo', 12, 2);
            $table->text('descrizione');
            $table->string('impronta', 64);
            $table->string('stato', 20)->default('nuova');
            $table->foreignUuid('movimento_id')->nullable()->constrained('movimenti')->nullOnDelete();
            $table->string('nome_file')->nullable();
            $table->timestamps();
            $table->unique(['associazione_id', 'impronta']);
            $table->index(['associazione_id', 'stato', 'data']);
        });

        Schema::create('mandati_sepa', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->string('intestatario', 70);
            $table->text('iban');
            $table->string('riferimento', 35);
            $table->date('firmato_il');
            $table->date('revocato_il')->nullable();
            $table->date('usato_il')->nullable();
            $table->timestamps();
            $table->unique(['associazione_id', 'riferimento']);
        });

        Schema::create('distinte_sepa', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->date('addebito_il');
            $table->string('messaggio', 35);
            $table->decimal('totale', 12, 2);
            $table->date('esito_il')->nullable();
            $table->timestamps();
        });

        Schema::create('addebiti_sepa', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('distinta_id')->constrained('distinte_sepa')->cascadeOnDelete();
            $table->foreignUuid('mandato_id')->constrained('mandati_sepa')->cascadeOnDelete();
            $table->foreignUuid('quota_id')->nullable()->constrained('quote')->nullOnDelete();
            $table->decimal('importo', 12, 2);
            $table->string('descrizione', 140);
            $table->string('esito', 20)->default('in_corso');
            $table->timestamps();
        });

        Schema::table('payment_gateway_settings', function (Blueprint $table): void {
            $table->boolean('satispay_enabled')->default(false)->after('paypal_webhook_id');
            $table->string('satispay_mode', 10)->default('live')->after('satispay_enabled');
            $table->string('satispay_key_id')->nullable()->after('satispay_mode');
            $table->text('satispay_private_key_encrypted')->nullable()->after('satispay_key_id');
        });
    }

    public function down(): void
    {
        Schema::table('payment_gateway_settings', function (Blueprint $table): void {
            $table->dropColumn(['satispay_enabled', 'satispay_mode', 'satispay_key_id', 'satispay_private_key_encrypted']);
        });
        Schema::dropIfExists('addebiti_sepa');
        Schema::dropIfExists('distinte_sepa');
        Schema::dropIfExists('mandati_sepa');
        Schema::dropIfExists('righe_banca');
    }
};

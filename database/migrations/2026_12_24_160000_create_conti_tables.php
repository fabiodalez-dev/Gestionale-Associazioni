<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Conti e casse, giroconti e conte di cassa. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conti', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('sede_id')->nullable()->constrained('sedi')->nullOnDelete();
            $table->string('nome', 100);
            $table->string('tipo', 20);
            $table->string('iban', 34)->nullable();
            // Metodi di pagamento che finiscono qui, separati da virgola
            $table->string('metodi', 255)->nullable();
            $table->decimal('saldo_iniziale', 12, 2)->default(0);
            $table->date('saldo_dal');
            $table->boolean('attivo')->default(true);
            $table->timestamps();
        });

        Schema::table('movimenti', function (Blueprint $table): void {
            $table->foreignUuid('conto_id')->nullable()->constrained('conti')->nullOnDelete();
        });

        Schema::create('giroconti', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('da_conto_id')->constrained('conti')->cascadeOnDelete();
            $table->foreignUuid('a_conto_id')->constrained('conti')->cascadeOnDelete();
            $table->date('data');
            $table->decimal('importo', 12, 2);
            $table->string('descrizione', 200)->nullable();
            $table->foreignUuid('registrato_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('conte_cassa', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('conto_id')->constrained('conti')->cascadeOnDelete();
            $table->date('data');
            $table->decimal('contato', 12, 2);
            $table->decimal('atteso', 12, 2);
            $table->string('nota', 500)->nullable();
            $table->foreignUuid('registrata_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conte_cassa');
        Schema::dropIfExists('giroconti');
        Schema::table('movimenti', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('conto_id');
        });
        Schema::dropIfExists('conti');
    }
};

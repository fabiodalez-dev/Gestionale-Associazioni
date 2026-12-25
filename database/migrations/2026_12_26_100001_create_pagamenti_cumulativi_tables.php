<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pagamento unico: più quote pagate in una volta, con gli importi fermati all'avvio. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pagamenti_cumulativi', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            // Chi paga: l'account del sito oppure il socio dall'area soci
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            $table->string('codice', 8);
            $table->decimal('importo', 10, 2);
            $table->string('gateway', 20)->nullable();
            $table->string('gateway_transaction_id')->nullable();
            $table->dateTime('incassato_il')->nullable();
            $table->dateTime('riepilogo_il')->nullable();
            $table->timestamps();
            $table->unique(['associazione_id', 'codice']);
        });

        Schema::create('pagamento_cumulativo_righe', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('pagamento_cumulativo_id')->constrained('pagamenti_cumulativi')->cascadeOnDelete();
            // Una quota eliminata dopo l'avvio non porta via la sua parte
            $table->foreignUuid('quota_id')->nullable()->constrained('quote')->nullOnDelete();
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            $table->unsignedSmallInteger('posizione');
            $table->string('descrizione', 150);
            $table->decimal('importo', 10, 2);
            $table->string('esito', 15)->nullable();
            $table->timestamps();
        });

        Schema::table('righe_banca', function (Blueprint $table): void {
            // Bonifico unico: i movimenti sono quelli delle quote, come per le distinte
            $table->foreignUuid('pagamento_cumulativo_id')->nullable()->constrained('pagamenti_cumulativi')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('righe_banca', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('pagamento_cumulativo_id');
        });
        Schema::dropIfExists('pagamento_cumulativo_righe');
        Schema::dropIfExists('pagamenti_cumulativi');
    }
};

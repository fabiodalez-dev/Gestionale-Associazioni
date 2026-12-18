<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Carnet di ingressi a scalare (issue #102, parte della #83): il carnet del
 * socio con il numero di ingressi, l'eventuale scadenza e l'eventuale serie
 * di eventi a cui vale; il registro degli ingressi scalati al check-in; il
 * flag "richiede carnet" sugli eventi. Tabelle nuove e una colonna con
 * default false: nessun dato esistente cambia.
 *
 * L'unicità evento + socio sul registro fa scalare al massimo un ingresso
 * per socio e per evento, anche con due scansioni simultanee. L'evento
 * eliminato definitivamente lascia la riga (evento_id a NULL): l'ingresso
 * resta scalato.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carnet', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('socio_id');
            $table->unsignedInteger('ingressi_totali');
            $table->unsignedInteger('ingressi_usati')->default(0);
            $table->date('data_scadenza')->nullable();
            // Serie di eventi ricorrenti (eventi.serie_id): niente chiave
            // esterna, la serie non ha una tabella propria
            $table->uuid('serie_id')->nullable();
            $table->text('note')->nullable();
            $table->uuid('creato_da')->nullable();
            $table->timestamps();

            $table->index(['associazione_id', 'socio_id']);
            $table->index(['associazione_id', 'data_scadenza']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('socio_id')->references('id')->on('soci')->cascadeOnDelete();
            $table->foreign('creato_da')->references('id')->on('utenti')->nullOnDelete();
        });

        Schema::create('carnet_ingressi', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('carnet_id');
            $table->uuid('evento_id')->nullable();
            $table->uuid('socio_id');
            $table->dateTime('usato_at');
            $table->uuid('operatore_id')->nullable();
            $table->timestamps();

            $table->unique(['evento_id', 'socio_id']);
            $table->index('carnet_id');

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('carnet_id')->references('id')->on('carnet')->cascadeOnDelete();
            $table->foreign('evento_id')->references('id')->on('eventi')->nullOnDelete();
            $table->foreign('socio_id')->references('id')->on('soci')->cascadeOnDelete();
            $table->foreign('operatore_id')->references('id')->on('utenti')->nullOnDelete();
        });

        Schema::table('eventi', function (Blueprint $table): void {
            $table->boolean('richiede_carnet')->default(false)->after('solo_soci');
        });
    }

    public function down(): void
    {
        Schema::table('eventi', function (Blueprint $table): void {
            $table->dropColumn('richiede_carnet');
        });

        Schema::dropIfExists('carnet_ingressi');
        Schema::dropIfExists('carnet');
    }
};

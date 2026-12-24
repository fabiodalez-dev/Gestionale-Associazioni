<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scheda riservata del minore, scritta dal tutore, ed entrate e uscite.
 * I dati sono cifrati: con la chiave dell'applicazione persa non si leggono più.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schede_minore', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->unique()->constrained('soci')->cascadeOnDelete();
            $table->mediumText('dati');
            $table->timestamp('aggiornata_il')->nullable()->index();
            $table->string('compilata_da', 200);
            $table->timestamp('consenso_il')->nullable();
            $table->timestamp('firmata_il')->nullable();
            $table->string('firmata_da', 200)->nullable();
            $table->string('firma_ip', 45)->nullable();
            $table->timestamps();
        });

        // Chi insegna apre le schede solo se lo autorizza chi le può leggere
        Schema::table('istruttori', fn (Blueprint $table) => $table->boolean('vede_schede_minori')->default(false));

        Schema::create('movimenti_ingresso', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('evento_id')->nullable()->constrained('eventi')->nullOnDelete();
            $table->string('tipo', 10);
            $table->timestamp('registrato_il')->nullable()->index();
            $table->text('con_chi')->nullable();
            $table->string('operatore', 200);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('istruttori', fn (Blueprint $table) => $table->dropColumn('vede_schede_minori'));
        Schema::dropIfExists('movimenti_ingresso');
        Schema::dropIfExists('schede_minore');
    }
};

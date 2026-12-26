<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Spazio esterno dove copiare i backup, ed esito della copia di ognuno. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('spazi_backup', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('tipo', 5);
            // Cifrato: indirizzo, utente e password
            $table->text('dati');
            $table->text('chiave_host')->nullable();
            $table->unsignedSmallInteger('copie');
            $table->boolean('attivo')->default(false);
            $table->timestamps();
        });
        Schema::table('esecuzioni_backup', function (Blueprint $table): void {
            $table->string('copia_stato', 15)->nullable()->index();
            $table->string('copia_errore', 500)->nullable();
            $table->unsignedTinyInteger('copia_tentativi')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('esecuzioni_backup', function (Blueprint $table): void {
            $table->dropIndex(['copia_stato']);
        });
        Schema::table('esecuzioni_backup', function (Blueprint $table): void {
            $table->dropColumn(['copia_stato', 'copia_errore', 'copia_tentativi']);
        });
        Schema::dropIfExists('spazi_backup');
    }
};

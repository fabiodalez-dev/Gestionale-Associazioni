<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account OpenID Connect collegato all'utente del pannello (#304): lo
 * identificano issuer e «sub», l'email serve solo a mostrarlo. Collation
 * binaria: due «sub» diversi solo per le maiuscole sono persone diverse.
 */
return new class extends Migration
{
    public function up(): void
    {
        // SQLite (nelle prove) distingue già le maiuscole
        $binaria = Schema::getConnection()->getDriverName() === 'sqlite' ? null : 'utf8mb4_bin';

        Schema::table('utenti', function (Blueprint $table) use ($binaria): void {
            $table->string('oidc_issuer')->collation($binaria)->nullable();
            $table->string('oidc_sub')->collation($binaria)->nullable();
            $table->string('oidc_email')->nullable();
            $table->unique(['oidc_issuer', 'oidc_sub']);
        });
    }

    public function down(): void
    {
        Schema::table('utenti', function (Blueprint $table): void {
            $table->dropUnique(['oidc_issuer', 'oidc_sub']);
            $table->dropColumn(['oidc_issuer', 'oidc_sub', 'oidc_email']);
        });
    }
};

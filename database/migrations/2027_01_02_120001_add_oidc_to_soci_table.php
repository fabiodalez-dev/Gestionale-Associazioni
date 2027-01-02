<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account OpenID Connect collegato alla scheda del socio (#500), come in
 * `utenti`. Unico per associazione: una persona può essere socia di più
 * associazioni della stessa installazione.
 */
return new class extends Migration
{
    public function up(): void
    {
        // SQLite (nelle prove) distingue già le maiuscole
        $binaria = Schema::getConnection()->getDriverName() === 'sqlite' ? null : 'utf8mb4_bin';

        Schema::table('soci', function (Blueprint $table) use ($binaria): void {
            $table->string('oidc_issuer')->collation($binaria)->nullable();
            $table->string('oidc_sub')->collation($binaria)->nullable();
            $table->string('oidc_email')->nullable();
            $table->unique(['associazione_id', 'oidc_issuer', 'oidc_sub'], 'uq_soci_oidc');
            // All'ingresso l'associazione non si sa ancora
            $table->index(['oidc_issuer', 'oidc_sub'], 'idx_soci_oidc');
        });
    }

    public function down(): void
    {
        Schema::table('soci', function (Blueprint $table): void {
            $table->dropUnique('uq_soci_oidc');
            $table->dropIndex('idx_soci_oidc');
            $table->dropColumn(['oidc_issuer', 'oidc_sub', 'oidc_email']);
        });
    }
};

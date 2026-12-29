<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sessione del provider OpenID Connect con cui si è entrati (#322): serve a chiuderla quando lo chiede lui. */
return new class extends Migration
{
    public function up(): void
    {
        // Come in `utenti`: maiuscole e minuscole contano
        $binaria = Schema::getConnection()->getDriverName() === 'sqlite' ? null : 'utf8mb4_bin';

        Schema::table('sessioni_staff', function (Blueprint $table) use ($binaria): void {
            $table->string('oidc_issuer')->collation($binaria)->nullable();
            $table->string('oidc_sid')->collation($binaria)->nullable();
            $table->index('oidc_sid', 'idx_sessioni_staff_oidc');
        });
    }

    public function down(): void
    {
        Schema::table('sessioni_staff', function (Blueprint $table): void {
            $table->dropIndex('idx_sessioni_staff_oidc');
            $table->dropColumn(['oidc_issuer', 'oidc_sid']);
        });
    }
};

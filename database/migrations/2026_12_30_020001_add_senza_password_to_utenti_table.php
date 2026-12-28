<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Chi ha accettato l'invito con Google o con l'SSO non ha scelto una password (#306). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('utenti', function (Blueprint $table): void {
            $table->boolean('senza_password')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('utenti', function (Blueprint $table): void {
            $table->dropColumn('senza_password');
        });
    }
};

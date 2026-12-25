<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('smtp_settings', function (Blueprint $table): void {
            $table->string('dkim_selettore', 63)->nullable()->after('last_test_at');
            $table->json('controllo_dominio')->nullable()->after('dkim_selettore');
            $table->dateTime('controllo_dominio_il')->nullable()->after('controllo_dominio');
        });
    }

    public function down(): void
    {
        Schema::table('smtp_settings', function (Blueprint $table): void {
            $table->dropColumn(['dkim_selettore', 'controllo_dominio', 'controllo_dominio_il']);
        });
    }
};

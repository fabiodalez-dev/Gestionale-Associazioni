<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ultimo giorno in cui un operatore può entrare, e per quale data gli amministratori sono già stati avvisati. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('utenti', function (Blueprint $table): void {
            $table->date('accesso_fino_al')->nullable();
            $table->date('accesso_avvisato_per')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('utenti', function (Blueprint $table): void {
            $table->dropColumn(['accesso_fino_al', 'accesso_avvisato_per']);
        });
    }
};

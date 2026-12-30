<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ricevute numerate delle donazioni (#379); il donatore può avere un nome di 150 caratteri. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ricevute', function (Blueprint $table): void {
            $table->string('intestatario_nome', 150)->nullable()->change();
            $table->foreignUuid('donazione_id')->nullable()->unique()->constrained('donazioni')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ricevute', function (Blueprint $table): void {
            $table->dropForeign(['donazione_id']);
            $table->dropUnique(['donazione_id']);
            $table->dropColumn('donazione_id');
        });
    }
};

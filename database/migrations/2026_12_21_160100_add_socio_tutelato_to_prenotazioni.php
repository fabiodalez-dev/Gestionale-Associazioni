<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prenotazioni', function (Blueprint $table): void {
            // Identificativo storico del beneficiario: il dato contabile resta
            // attribuito anche se il profilo del socio viene eliminato.
            $table->uuid('socio_tutelato_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('prenotazioni', function (Blueprint $table): void {
            $table->dropIndex(['socio_tutelato_id']);
            $table->dropColumn('socio_tutelato_id');
        });
    }
};

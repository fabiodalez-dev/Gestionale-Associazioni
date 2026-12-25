<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tessere', function (Blueprint $table): void {
            $table->dateTime('inviata_il')->nullable()->after('evento_creazione_id');
        });
        // Tessera di cui parla l'email: si ricontrolla prima di spedire
        Schema::table('email_queue', function (Blueprint $table): void {
            $table->foreignUuid('tessera_id')->nullable()->after('socio_id')->constrained('tessere')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('email_queue', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('tessera_id');
        });
        Schema::table('tessere', function (Blueprint $table): void {
            $table->dropColumn('inviata_il');
        });
    }
};

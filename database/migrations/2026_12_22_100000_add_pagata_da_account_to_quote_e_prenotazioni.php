<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Account che ha completato il pagamento online. Vuoto per i pagamenti
        // precedenti, allo sportello o dal link pubblico.
        Schema::table('quote', function (Blueprint $table): void {
            $table->uuid('pagata_da_account_id')->nullable()->index();
        });

        Schema::table('prenotazioni', function (Blueprint $table): void {
            $table->uuid('pagata_da_account_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('prenotazioni', function (Blueprint $table): void {
            $table->dropIndex(['pagata_da_account_id']);
            $table->dropColumn('pagata_da_account_id');
        });

        Schema::table('quote', function (Blueprint $table): void {
            $table->dropIndex(['pagata_da_account_id']);
            $table->dropColumn('pagata_da_account_id');
        });
    }
};

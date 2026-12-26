<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Vuoto: le visite non si cancellano mai
        Schema::table('plugin_registro_visite_impostazioni', function (Blueprint $table): void {
            $table->unsignedSmallInteger('mesi')->nullable()->after('nota');
        });
    }
};

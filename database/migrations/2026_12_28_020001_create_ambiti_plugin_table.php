<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * In quali associazioni vale un plugin. Senza una riga vale in tutte, come per
 * quelli accesi prima; con la riga solo nei tag e nelle associazioni elencati.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ambiti_plugin', function (Blueprint $table): void {
            $table->string('plugin', 40)->primary();
            $table->json('tag');
            $table->json('associazioni');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ambiti_plugin');
    }
};

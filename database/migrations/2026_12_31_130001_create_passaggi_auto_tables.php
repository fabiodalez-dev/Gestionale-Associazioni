<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Passaggi in auto fra chi va a un evento o a una gara: chi guida e chi sale. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passaggi_auto', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('evento_id')->nullable()->constrained('eventi')->cascadeOnDelete();
            $table->foreignUuid('convocazione_id')->nullable()->constrained('convocazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->boolean('da_tutore')->default(false);
            $table->unsignedTinyInteger('posti');
            $table->string('partenza', 200);
            $table->string('nota', 300)->nullable();
            $table->string('telefono', 30);
            $table->timestamps();
        });
        Schema::create('passaggi_auto_posti', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('passaggio_id')->constrained('passaggi_auto')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->foreignUuid('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->boolean('da_tutore')->default(false);
            $table->string('telefono', 30);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passaggi_auto_posti');
        Schema::dropIfExists('passaggi_auto');
    }
};

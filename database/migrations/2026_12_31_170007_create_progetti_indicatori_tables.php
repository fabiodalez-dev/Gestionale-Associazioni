<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Risultati misurabili dei progetti: cosa si conta e quanto si è fatto, per data (#423). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('progetti_indicatori', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('progetto_id')->constrained('progetti')->cascadeOnDelete();
            $table->string('nome', 150);
            $table->string('unita', 40);
            $table->decimal('valore_previsto', 12, 2)->nullable();
            $table->boolean('pubblico')->default(false);
            $table->unsignedSmallInteger('ordine')->default(0);
            $table->timestamps();
        });
        Schema::create('progetti_rilevazioni', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('indicatore_id')->constrained('progetti_indicatori')->cascadeOnDelete();
            $table->date('data');
            $table->decimal('valore', 12, 2);
            $table->string('nota')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('progetti_rilevazioni');
        Schema::dropIfExists('progetti_indicatori');
    }
};

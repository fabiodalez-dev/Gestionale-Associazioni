<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ore proposte dall'istruttore dall'area soci: contano solo dopo l'approvazione
        Schema::create('proposte_ore', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('istruttore_id')->constrained('istruttori')->cascadeOnDelete();
            $table->foreignUuid('corso_id')->nullable()->constrained('corsi')->nullOnDelete();
            $table->date('data');
            $table->decimal('ore', 5, 2);
            $table->string('note', 500);
            $table->string('stato', 12)->default('in_attesa');
            $table->string('motivo', 500)->nullable();
            $table->dateTime('valutata_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposte_ore');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tutele', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->date('valida_dal');
            $table->date('valida_al')->nullable();
            $table->timestamp('verificata_at');
            $table->timestamp('revocata_at')->nullable();
            $table->foreignUuid('creata_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->foreignUuid('revocata_da')->nullable()->constrained('utenti')->nullOnDelete();
            $table->timestamps();
            $table->index(['associazione_id', 'account_id', 'socio_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tutele');
    }
};

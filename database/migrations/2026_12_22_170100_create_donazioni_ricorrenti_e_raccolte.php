<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Donazioni ricorrenti, dati per la detrazione e raccolte fondi occasionali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donazioni_ricorrenti', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('donatore_nome', 150)->nullable();
            $table->string('donatore_email');
            $table->string('donatore_codice_fiscale', 16)->nullable();
            $table->decimal('importo', 10, 2);
            $table->string('frequenza', 10)->default('month');
            $table->boolean('anonimo')->default(false);
            $table->boolean('no_precompilata')->default(false);
            $table->string('stato', 20)->default('in_attesa');
            $table->string('stripe_subscription_id')->nullable();
            $table->timestamp('terminata_il')->nullable();
            $table->timestamps();
            $table->index(['associazione_id', 'stato']);
        });

        Schema::create('raccolte_fondi', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('nome', 150);
            $table->date('dal');
            $table->date('al');
            $table->string('luogo', 150)->nullable();
            $table->text('relazione')->nullable();
            $table->date('depositata_il')->nullable();
            $table->timestamps();
        });

        Schema::table('donazioni', function (Blueprint $table): void {
            $table->string('donatore_codice_fiscale', 16)->nullable()->after('pagata_at');
            $table->boolean('no_precompilata')->default(false)->after('donatore_codice_fiscale');
            $table->date('rimborsata_il')->nullable()->after('no_precompilata');
            $table->foreignUuid('ricorrenza_id')->nullable()->after('rimborsata_il')->constrained('donazioni_ricorrenti')->nullOnDelete();
        });

        Schema::table('movimenti', function (Blueprint $table): void {
            $table->foreignUuid('raccolta_id')->nullable()->after('progetto_id')->constrained('raccolte_fondi')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('movimenti', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('raccolta_id');
        });
        Schema::table('donazioni', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('ricorrenza_id');
            $table->dropColumn(['donatore_codice_fiscale', 'no_precompilata', 'rimborsata_il']);
        });
        Schema::dropIfExists('raccolte_fondi');
        Schema::dropIfExists('donazioni_ricorrenti');
    }
};

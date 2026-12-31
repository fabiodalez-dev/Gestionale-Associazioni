<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Passkey con cui un socio entra nell'area soci (#420): qui c'è solo la chiave pubblica. */
return new class extends Migration
{
    public function up(): void
    {
        // Gli identificativi distinguono maiuscole e minuscole
        $binaria = Schema::getConnection()->getDriverName() === 'sqlite' ? null : 'utf8mb4_bin';

        Schema::create('passkey_soci', function (Blueprint $table) use ($binaria): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->constrained('soci')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('credential_id', 500)->collation($binaria)->unique();
            $table->text('credential');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkey_soci');
    }
};

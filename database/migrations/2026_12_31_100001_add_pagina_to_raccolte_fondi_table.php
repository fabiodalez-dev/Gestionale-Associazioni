<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pagina sul sito di una raccolta fondi, e la raccolta a cui va una donazione. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('raccolte_fondi', function (Blueprint $table): void {
            $table->boolean('pubblica')->default(false);
            $table->text('testo')->nullable();
            $table->decimal('obiettivo', 10, 2)->nullable();
        });
        Schema::table('donazioni', function (Blueprint $table): void {
            $table->foreignUuid('raccolta_id')->nullable()->constrained('raccolte_fondi')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('donazioni', fn (Blueprint $table) => $table->dropConstrainedForeignId('raccolta_id'));
        Schema::table('raccolte_fondi', fn (Blueprint $table) => $table->dropColumn(['pubblica', 'testo', 'obiettivo']));
    }
};

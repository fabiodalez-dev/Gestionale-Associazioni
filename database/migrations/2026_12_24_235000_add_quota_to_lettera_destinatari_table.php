<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Quota di cui parla la lettera: serve per stampare il codice giusto nella causale del bonifico. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lettera_destinatari', function (Blueprint $table): void {
            $table->foreignUuid('quota_id')->nullable()->constrained('quote')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lettera_destinatari', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('quota_id');
        });
    }
};

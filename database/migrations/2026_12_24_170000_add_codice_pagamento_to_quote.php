<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Codice breve da scrivere nella causale del bonifico; le quote già aperte lo ricevono al primo uso. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quote', function (Blueprint $table): void {
            $table->string('codice_pagamento', 8)->nullable();
            $table->unique(['associazione_id', 'codice_pagamento'], 'quote_codice_pagamento_unique');
        });
    }

    public function down(): void
    {
        Schema::table('quote', function (Blueprint $table): void {
            // MySQL usa questo indice per la chiave verso associazioni se non ce n'è un altro
            $table->dropUnique('quote_codice_pagamento_unique');
            $table->dropColumn('codice_pagamento');
        });
    }
};

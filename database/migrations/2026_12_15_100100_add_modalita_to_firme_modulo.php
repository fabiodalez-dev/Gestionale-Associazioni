<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Firma dei moduli pubblici da tastiera (modalità ASD/SSD, issue #83, fase
 * 8): chi non può firmare nel riquadro scrive il nome e conferma. La firma
 * resta elettronica semplice; `modalita` dice come è stata data. Le firme
 * esistenti sono state tutte disegnate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('firme_modulo', function (Blueprint $table) {
            // Valori ammessi: 'disegnata' | 'digitata'
            $table->string('modalita', 15)->default('disegnata')->after('in_qualita_di');
        });
    }

    public function down(): void
    {
        Schema::table('firme_modulo', function (Blueprint $table) {
            $table->dropColumn('modalita');
        });
    }
};

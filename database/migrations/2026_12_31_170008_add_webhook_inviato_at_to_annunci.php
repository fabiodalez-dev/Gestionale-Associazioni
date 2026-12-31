<?php

use App\Support\OraItaliana;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Annunci: quando i programmi collegati hanno saputo che è visibile (#412). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('annunci', function (Blueprint $table): void {
            $table->timestamp('webhook_inviato_at')->nullable();
        });
        // Quelli già visibili non sono una novità: senza questo partirebbero tutti insieme
        DB::table('annunci')->whereNotNull('pubblicato_dal')->where('pubblicato_dal', '<=', OraItaliana::adesso())->update(['webhook_inviato_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('annunci', function (Blueprint $table): void {
            $table->dropColumn('webhook_inviato_at');
        });
    }
};

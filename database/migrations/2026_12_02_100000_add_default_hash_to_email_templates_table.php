<?php

use App\Services\Email\DefaultEmailTemplates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * default_hash: impronta (sha256 di nome|oggetto|corpo_html) del predefinito
 * da cui è nato il template. Serve a DefaultEmailTemplates::sincronizza()
 * per riconoscere i template mai personalizzati e portarli al nuovo testo
 * quando un predefinito cambia.
 *
 * Backfill: le righe ancora identiche al predefinito attuale ricevono il suo
 * hash; le altre restano null (personalizzate, o di un predefinito che non si
 * può più riconoscere).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('email_templates', 'default_hash')) {
            Schema::table('email_templates', function (Blueprint $table) {
                $table->string('default_hash', 64)->nullable()->after('corpo_json');
            });
        }

        $predefiniti = DefaultEmailTemplates::all();

        DB::table('email_templates')
            ->whereIn('codice', array_keys($predefiniti))
            ->whereNull('default_hash')
            ->whereNull('corpo_json')
            ->orderBy('id')
            ->select(['id', 'codice', 'nome', 'oggetto', 'corpo_html'])
            ->chunk(200, function ($righe) use ($predefiniti): void {
                foreach ($righe as $riga) {
                    $hash = DefaultEmailTemplates::hash(['nome' => (string) $riga->nome, 'oggetto' => (string) $riga->oggetto, 'corpo_html' => (string) $riga->corpo_html]);
                    if ($hash === DefaultEmailTemplates::hash($predefiniti[$riga->codice])) {
                        DB::table('email_templates')->where('id', $riga->id)->update(['default_hash' => $hash]);
                    }
                }
            });

        // Predefiniti di versioni precedenti (STORICO) portati a quello attuale
        DefaultEmailTemplates::sincronizza();
    }

    public function down(): void
    {
        if (Schema::hasColumn('email_templates', 'default_hash')) {
            Schema::table('email_templates', function (Blueprint $table) {
                $table->dropColumn('default_hash');
            });
        }
    }
};

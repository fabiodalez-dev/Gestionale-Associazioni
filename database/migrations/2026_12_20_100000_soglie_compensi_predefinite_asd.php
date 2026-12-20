<?php

use App\Settings\AsdSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Modalità ASD/SSD (issue #83): le soglie dei compensi degli istruttori
 * erano vuote di default e il riepilogo non avvisava mai. Le associazioni
 * che hanno salvato la configurazione ASD con le soglie vuote ricevono le
 * soglie predefinite (5.000 e 15.000 €); quelle mai salvate le leggono già
 * da AsdSettings. Un elenco vuoto salvato dopo questa migration resta vuoto.
 */
return new class extends Migration
{
    public function up(): void
    {
        $vuote = DB::table('settings')
            ->where('group', AsdSettings::group())
            ->where('name', 'compensi_soglie')
            ->get(['id', 'payload'])
            ->filter(fn (object $riga) => json_decode((string) $riga->payload, true) === []);

        foreach ($vuote as $riga) {
            DB::table('settings')->where('id', $riga->id)->update([
                'payload' => json_encode(AsdSettings::COMPENSI_SOGLIE_DEFAULT),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Le soglie predefinite restano: non si distinguono da quelle scelte
    }
};

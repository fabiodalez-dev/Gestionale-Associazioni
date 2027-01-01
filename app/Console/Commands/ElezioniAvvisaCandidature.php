<?php

namespace App\Console\Commands;

use App\Models\Elezione;
use App\Services\Struttura\ElezioniService;
use App\Support\OraItaliana;
use Illuminate\Console\Command;

/**
 * Elezioni (issue #9): il primo giorno del periodo delle candidature avvisa
 * per email i soci con diritto di voto. Serve per le elezioni create prima
 * dell'apertura; quelle create a candidature già aperte avvisano subito.
 * Ritenta anche gli avvisi non partiti per un errore di invio: le
 * candidature finché il periodo è aperto, il risultato di un'elezione
 * proclamata. Idempotente: ogni elezione avvisa una volta sola
 * (candidature_avvisate_at, risultato_avvisato_at).
 */
class ElezioniAvvisaCandidature extends Command
{
    protected $signature = 'elezioni:avvisa-candidature';

    protected $description = 'Avvisa i soci con diritto di voto dell\'apertura delle candidature alle elezioni (e ritenta gli avvisi del risultato non partiti)';

    public function handle(ElezioniService $elezioni): int
    {
        $oggi = OraItaliana::oggi()->toDateString();
        $avvisati = 0;

        Elezione::query()
            ->withoutGlobalScopes()
            ->where('stato', Elezione::STATO_CANDIDATURE)
            ->whereNull('candidature_avvisate_at')
            ->whereDate('candidature_dal', '<=', $oggi)
            ->whereDate('candidature_al', '>=', $oggi)
            ->whereHas('associazione', fn ($q) => $q->where('attiva', true))
            ->get()
            ->each(function (Elezione $elezione) use ($elezioni, &$avvisati): void {
                $avvisati += $elezioni->avvisaCandidatureAperte($elezione);
            });

        $this->info("Soci avvisati dell'apertura delle candidature: {$avvisati}");

        $avvisati = 0;

        Elezione::query()
            ->withoutGlobalScopes()
            ->where('stato', Elezione::STATO_PROCLAMATA)
            ->whereNull('risultato_avvisato_at')
            ->whereHas('associazione', fn ($q) => $q->where('attiva', true))
            ->get()
            ->each(function (Elezione $elezione) use ($elezioni, &$avvisati): void {
                $avvisati += $elezioni->avvisaRisultato($elezione);
            });

        if ($avvisati > 0) {
            $this->info("Soci avvisati del risultato (nuovo tentativo): {$avvisati}");
        }

        return self::SUCCESS;
    }
}

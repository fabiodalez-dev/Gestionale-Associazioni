<?php

namespace App\Console\Commands;

use App\Models\Associazione;
use App\Services\Rinnovi\AperturaAnnoService;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Apertura anno sociale da CLI (f.5 del piano Vita sociale): genera in
 * bulk le quote dell'anno per i soci Attivi (idempotente: salta i soci
 * che hanno già una quota per l'anno). Default: il prossimo anno sociale
 * di ogni tenant attivo (la prossima stagione per le ASD a stagione). Con --dry-run mostra solo l'anteprima.
 */
class RinnoviApriAnno extends Command
{
    protected $signature = 'rinnovi:apri-anno
                            {anno? : Anno sociale da aprire (default: il prossimo di ogni associazione)}
                            {--associazione= : Limita l\'apertura a un solo tenant (UUID)}
                            {--scadenza= : Entro quando pagare (AAAA-MM-GG; senza, il termine dei rinnovi o la fine dell\'anno)}
                            {--dry-run : Mostra solo l\'anteprima senza generare le quote}';

    protected $description = 'Apre l\'anno sociale generando in bulk le quote per i soci attivi';

    public function handle(AperturaAnnoService $apertura): int
    {
        $annoRichiesto = $this->argument('anno') ? (int) $this->argument('anno') : null;

        if ($annoRichiesto !== null && ($annoRichiesto < 2000 || $annoRichiesto > 2100)) {
            $this->error("Anno non valido: {$annoRichiesto}");

            return self::FAILURE;
        }

        $scadenza = $this->option('scadenza') ?: null;
        if ($scadenza !== null && (! Carbon::hasFormat($scadenza, 'Y-m-d') || $scadenza < now('Europe/Rome')->toDateString())) {
            $this->error("Scadenza non valida: {$scadenza}. Scrivila come 2027-03-31, da oggi in poi.");

            return self::FAILURE;
        }

        $query = Associazione::query()->where('attiva', true);

        if ($id = $this->option('associazione')) {
            $query->whereKey($id);
        }

        $totale = 0;

        foreach ($query->orderBy('nome')->cursor() as $associazione) {
            // Senza anno: il prossimo anno sociale dell'associazione (per le
            // ASD a stagione la prossima stagione sportiva, issue #83)
            $annoSociale = AnnoSociale::per($associazione);
            $anno = $annoRichiesto ?? $annoSociale->corrente() + 1;
            $anteprima = $apertura->anteprima($associazione, $anno);

            if ($this->option('dry-run')) {
                $this->line(sprintf(
                    '%s — soci attivi: %d, già aperte: %d, da generare: %d (totale € %s)',
                    $associazione->nome,
                    $anteprima['soci_attivi'],
                    $anteprima['gia_aperte'],
                    $anteprima['da_generare'],
                    number_format($anteprima['importo_totale'], 2, ',', '.')
                ));

                continue;
            }

            $create = $apertura->apri($associazione, $anno, $scadenza);
            $totale += $create;

            $this->line("{$associazione->nome}: {$create} quote generate per {$annoSociale->conArticolo($anno)}.");
        }

        if (! $this->option('dry-run')) {
            $this->info($annoRichiesto !== null
                ? "Apertura anno {$annoRichiesto} completata: {$totale} quote generate."
                : "Apertura del prossimo anno sociale completata: {$totale} quote generate.");
        }

        return self::SUCCESS;
    }
}

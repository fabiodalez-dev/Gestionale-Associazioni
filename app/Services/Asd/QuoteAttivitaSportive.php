<?php

namespace App\Services\Asd;

use App\Models\Quota;
use App\Models\Socio;
use App\Services\Tessere\AnnoSociale;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Quote di corsi, carnet e centri estivi (modalità ASD/SSD, issue #83).
 * Mai associative: non emettono la tessera, non attivano il socio e non
 * contano per rinnovi, solleciti e assemblee (vedi Quota::CATEGORIA_*).
 * L'anno è quello sociale in corso (la stagione per le ASD a stagione).
 */
class QuoteAttivitaSportive
{
    /** Giorni concessi per il pagamento dalla creazione della quota. */
    public const GIORNI_PAGAMENTO = 30;

    public function crea(
        Socio $socio,
        string $categoria,
        float $importo,
        string $descrizione,
        Model $riferimento,
        ?int $anno = null,
        ?CarbonInterface $scadenza = null,
        ?string $natura = null,
    ): Quota {
        if ($categoria === Quota::CATEGORIA_ASSOCIATIVA || ! array_key_exists($categoria, Quota::CATEGORIE)) {
            throw new \InvalidArgumentException("Categoria non valida per una quota di attività sportiva: {$categoria}");
        }

        return Quota::query()->create([
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'anno' => $anno ?? AnnoSociale::delSocio($socio)->corrente(),
            'importo' => round($importo, 2),
            'data_scadenza' => ($scadenza ?? today()->addDays(self::GIORNI_PAGAMENTO))->toDateString(),
            'stato' => Quota::STATO_DA_PAGARE,
            'tipo' => mb_substr($descrizione, 0, 100),
            'categoria' => $categoria,
            'riferimento_type' => $riferimento->getMorphClass(),
            'riferimento_id' => $riferimento->getKey(),
            // Natura fiscale del piano o del corso (fase 6), letta dalla ricevuta
            'natura' => $natura,
        ]);
    }
}

<?php

namespace App\Services\AreaSoci;

use App\Models\Associazione;
use App\Models\Socio;
use App\Settings\AreaSociSettings;

/**
 * Vista semplice dell'area soci, se l'associazione l'ha scelta: quattro voci
 * principali, uguali nella pagina iniziale e nel menu. Il resto va in «Altro».
 */
class VistaSemplice
{
    /** @return list<array{rotta: string, url: string, icona: string, etichetta: string}> vuoto se è spenta */
    public function pulsanti(Socio $socio): array
    {
        $associazione = Associazione::query()->find($socio->associazione_id);
        if ($associazione === null || ! $associazione->impostazioni(AreaSociSettings::class)->vista_semplice) {
            return [];
        }

        return [
            ['rotta' => 'area-soci.tessere', 'url' => route('area-soci.tessere'), 'icona' => 'bi-credit-card-2-front', 'etichetta' => __('La mia tessera')],
            ['rotta' => 'area-soci.quote', 'url' => route('area-soci.quote'), 'icona' => 'bi-wallet2', 'etichetta' => __('Da pagare')],
            // Senza sito pubblico restano le prenotazioni già fatte
            ['rotta' => 'area-soci.prenotazioni.index', 'url' => $associazione->frontend_pubblico_attivo && filled($associazione->slug)
                ? route('pubblico.eventi.index', $associazione->slug)
                : route('area-soci.prenotazioni.index'), 'icona' => 'bi-calendar-event', 'etichetta' => __('Eventi')],
            ['rotta' => '', 'url' => route('area-soci.dashboard').'#aiuto', 'icona' => 'bi-question-circle', 'etichetta' => __('Chiedi aiuto')],
        ];
    }
}

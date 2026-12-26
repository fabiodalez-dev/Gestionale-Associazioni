<?php

namespace App\Services\Integrita\Regole;

use App\Services\Integrita\RegolaIntegrita;
use App\Support\ModalitaAsdAttiva;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Più tessere non annullate per lo stesso socio e anno: la stessa anomalia di
 * VincoloTessereAnnoService::doppioni(), che ha già la sua pagina in Tessere.
 * Qui solo il conteggio e il rimando.
 */
class TessereDoppie implements RegolaIntegrita
{
    public function codice(): string
    {
        return 'tessere-doppie';
    }

    public function titolo(): string
    {
        return 'Tessere doppie per socio e anno';
    }

    public function query(?string $associazioneId): Builder
    {
        return DB::table('tessere')
            ->join('soci', 'soci.id', '=', 'tessere.socio_id')
            ->where('tessere.stato', '<>', 'Annullata')
            ->when($associazioneId !== null, fn ($q) => $q->where('soci.associazione_id', $associazioneId))
            ->groupBy('tessere.socio_id', 'tessere.anno_validita', 'soci.associazione_id', 'soci.cognome', 'soci.nome')
            ->havingRaw('COUNT(*) > 1')
            ->select([
                'tessere.socio_id as id',
                'soci.associazione_id',
                'tessere.anno_validita as anno',
                'soci.cognome',
                'soci.nome',
                DB::raw('COUNT(*) as totale'),
            ])
            ->orderBy('soci.cognome');
    }

    public function descrivi(object $riga): string
    {
        return "{$riga->cognome} {$riga->nome}: {$riga->totale} tessere per il ".ModalitaAsdAttiva::annoSociale($riga->associazione_id)->scritto((int) $riga->anno);
    }

    public function riparabile(): bool
    {
        return false;
    }

    public function ripara(string $associazioneId): int
    {
        return 0;
    }

    public function istruzioniManuali(): string
    {
        return 'Sistema i doppioni dalla pagina Tessere, sezione "Tessere doppie".';
    }
}

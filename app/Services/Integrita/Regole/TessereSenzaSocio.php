<?php

namespace App\Services\Integrita\Regole;

use App\Services\Integrita\RegolaIntegrita;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Tessere non annullate di un socio che non c'è più o che è nel cestino.
 * Non riparabile in automatico: annullare la tessera o ripristinare il socio
 * è una scelta dell'associazione.
 */
class TessereSenzaSocio implements RegolaIntegrita
{
    public function codice(): string
    {
        return 'tessere-senza-socio';
    }

    public function titolo(): string
    {
        return 'Tessere di soci eliminati o nel cestino';
    }

    public function query(?string $associazioneId): Builder
    {
        return DB::table('tessere')
            ->leftJoin('soci', 'soci.id', '=', 'tessere.socio_id')
            ->where('tessere.stato', '<>', 'Annullata')
            ->where(fn ($q) => $q->whereNull('soci.id')->orWhereNotNull('soci.deleted_at'))
            ->when($associazioneId !== null, fn ($q) => $q->where('tessere.associazione_id', $associazioneId))
            ->select('tessere.id', 'tessere.associazione_id', 'tessere.numero_tessera', 'soci.id as socio', 'soci.cognome', 'soci.nome')
            ->orderBy('tessere.id');
    }

    public function descrivi(object $riga): string
    {
        return $riga->socio === null
            ? "Tessera {$riga->numero_tessera}: il socio non esiste più"
            : "Tessera {$riga->numero_tessera}: {$riga->cognome} {$riga->nome} è nel cestino";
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
        return 'Ripristina il socio dal cestino oppure annulla la tessera dalla pagina Tessere.';
    }
}

<?php

namespace App\Services\Integrita\Regole;

use App\Models\Quota;
use App\Services\Integrita\RegolaIntegrita;
use App\Support\ModalitaAsdAttiva;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Più quote dello stesso tipo per lo stesso socio e anno. Riparazione: si
 * eliminano solo le copie da pagare con lo stesso importo di un'altra quota
 * del gruppo e senza movimento di prima nota; si tiene la pagata o, se
 * nessuna lo è, la più vecchia. Le altre combinazioni restano da guardare.
 */
class QuoteDoppie implements RegolaIntegrita
{
    public function codice(): string
    {
        return 'quote-doppie';
    }

    public function titolo(): string
    {
        return 'Quote doppie per socio e anno';
    }

    public function query(?string $associazioneId): Builder
    {
        return DB::table('quote')
            ->join('soci', 'soci.id', '=', 'quote.socio_id')
            ->when($associazioneId !== null, fn ($q) => $q->where('quote.associazione_id', $associazioneId))
            // Solo le quote sociali: più corsi o carnet nello stesso anno sono normali (modalità ASD)
            ->where('quote.categoria', Quota::CATEGORIA_ASSOCIATIVA)
            ->whereNull('quote.annullata_at')
            ->groupBy('quote.socio_id', 'quote.anno', 'quote.tipo', 'quote.associazione_id', 'soci.cognome', 'soci.nome')
            ->havingRaw('COUNT(*) > 1')
            ->select([
                'quote.socio_id as id',
                'quote.associazione_id',
                'quote.anno',
                'quote.tipo',
                'soci.cognome',
                'soci.nome',
                DB::raw('COUNT(*) as totale'),
            ])
            ->orderBy('soci.cognome');
    }

    public function descrivi(object $riga): string
    {
        return "{$riga->cognome} {$riga->nome}: {$riga->totale} quote «{$riga->tipo}» per il ".ModalitaAsdAttiva::annoSociale($riga->associazione_id)->scritto((int) $riga->anno);
    }

    public function riparabile(): bool
    {
        return true;
    }

    public function ripara(string $associazioneId): int
    {
        $eliminate = 0;

        foreach ($this->query($associazioneId)->get() as $gruppo) {
            $quote = Quota::allTenants()
                ->associative()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $gruppo->id)
                ->where('anno', $gruppo->anno)
                ->where('tipo', $gruppo->tipo)
                ->orderByRaw('CASE WHEN data_pagamento IS NULL THEN 1 ELSE 0 END')
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();

            $tenuta = $quote->shift();

            foreach ($quote as $copia) {
                $stessoImporto = round((float) $copia->importo, 2) === round((float) $tenuta->importo, 2);
                $senzaMovimento = ! DB::table('movimenti')
                    ->where('origine_type', $copia->getMorphClass())
                    ->where('origine_id', $copia->id)
                    ->exists();

                if ($copia->data_pagamento === null && $stessoImporto && $senzaMovimento) {
                    $copia->delete();
                    $eliminate++;
                }
            }
        }

        return $eliminate;
    }

    public function istruzioniManuali(): string
    {
        return 'Le copie pagate o con importo diverso vanno controllate a mano dalla pagina Quote e pagamenti.';
    }
}

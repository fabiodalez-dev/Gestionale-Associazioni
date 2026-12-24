<?php

namespace App\Services\Integrita\Regole;

use App\Models\Donazione;
use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Services\Integrita\RegolaIntegrita;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Movimenti di prima nota collegati a una quota, prenotazione o donazione
 * che non esiste più. Il movimento è contabilità: non si tocca in
 * automatico.
 */
class MovimentiSenzaOrigine implements RegolaIntegrita
{
    public function codice(): string
    {
        return 'movimenti-senza-origine';
    }

    public function titolo(): string
    {
        return 'Movimenti collegati a record inesistenti';
    }

    /** @return array<string, string> classe dell'origine => tabella */
    private function origini(): array
    {
        return [
            (new Quota)->getMorphClass() => 'quote',
            (new Prenotazione)->getMorphClass() => 'prenotazioni',
            (new PagamentoPrenotazione)->getMorphClass() => 'pagamenti_prenotazione',
            (new Donazione)->getMorphClass() => 'donazioni',
        ];
    }

    public function query(?string $associazioneId): Builder
    {
        $origini = $this->origini();

        return DB::table('movimenti')
            ->whereNotNull('movimenti.origine_type')
            ->where(function ($q) use ($origini): void {
                foreach ($origini as $classe => $tabella) {
                    $q->orWhere(fn ($r) => $r->where('movimenti.origine_type', $classe)
                        ->whereNotExists(fn ($s) => $s->selectRaw('1')->from($tabella)->whereColumn("{$tabella}.id", 'movimenti.origine_id')));
                }
            })
            ->when($associazioneId !== null, fn ($q) => $q->where('movimenti.associazione_id', $associazioneId))
            ->select('movimenti.id', 'movimenti.associazione_id', 'movimenti.data', 'movimenti.importo', 'movimenti.descrizione', 'movimenti.origine_type')
            ->orderBy('movimenti.data');
    }

    public function descrivi(object $riga): string
    {
        return sprintf(
            'Movimento del %s di € %s (%s): %s non trovata',
            substr((string) $riga->data, 0, 10),
            number_format((float) $riga->importo, 2, ',', '.'),
            (string) ($riga->descrizione ?? ''),
            strtolower(class_basename((string) $riga->origine_type))
        );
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
        return 'Verifica il movimento in Prima nota: correggilo o annotane il motivo, l\'origine non è più nel gestionale.';
    }
}

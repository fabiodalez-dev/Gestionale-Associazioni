<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\Donazione;
use App\Services\Struttura\LogoAssociazione;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Donazioni di un anno per donatore: stesso codice fiscale e stessa email.
 * Chi ha donato con email diverse ha un riepilogo per ciascuna.
 *
 * @phpstan-type Donatore array{id: string, nome: string, email: string|null, codice_fiscale: string|null, donazioni: Collection<int, Donazione>, tracciabile: float, contanti: float}
 */
class RiepilogoDonazioni
{
    /**
     * @return Collection<int, Donatore>
     */
    public function donatori(string $associazioneId, int $anno): Collection
    {
        $donazioni = Donazione::allTenants()->where('associazione_id', $associazioneId)->pagate()
            ->whereBetween('pagata_at', OraItaliana::anno($anno))
            // Rimborsata nello stesso anno: come se non fosse mai arrivata
            ->where(fn ($q) => $q->whereNull('rimborsata_il')->orWhereYear('rimborsata_il', '>', $anno))
            ->orderBy('pagata_at')->get();

        return $donazioni
            ->filter(fn (Donazione $d) => filled($d->donatore_codice_fiscale) || filled($d->donatore_email))
            // Codice fiscale ed email li scrive chi dona, senza verifica: unire
            // donazioni con email diverse manderebbe i dati di uno all'altro
            ->groupBy(fn (Donazione $d) => $d->donatore_codice_fiscale.'|'.Str::lower((string) $d->donatore_email))
            ->map(function (Collection $sue): array {
                /** @var Donatore $donatore */
                $donatore = [
                    'id' => (string) $sue->first()?->id,
                    'nome' => (string) ($sue->pluck('donatore_nome')->filter()->last() ?? $sue->first()?->donatore_email),
                    'email' => $sue->pluck('donatore_email')->filter()->last(),
                    'codice_fiscale' => $sue->pluck('donatore_codice_fiscale')->filter()->last(),
                    'donazioni' => $sue->values(),
                    'tracciabile' => (float) $sue->filter->isTracciabile()->sum('importo'),
                    'contanti' => (float) $sue->reject->isTracciabile()->sum('importo'),
                ];

                return $donatore;
            })->sortBy(fn (array $d) => Str::lower($d['nome']))->values();
    }

    /**
     * Donatore di cui la donazione indicata fa parte.
     *
     * @return Donatore|null
     */
    public function donatore(string $associazioneId, int $anno, string $donazioneId): ?array
    {
        return $this->donatori($associazioneId, $anno)->first(fn (array $d) => $d['donazioni']->contains('id', $donazioneId));
    }

    /**
     * @param  Donatore  $donatore
     */
    public function pdf(Associazione $associazione, int $anno, array $donatore): string
    {
        return Pdf::loadView('economia.donazioni.attestazione', [
            'associazione' => $associazione,
            'anno' => $anno,
            'donatore' => $donatore,
            'testo' => $associazione->datiDonazioni()->testo_attestazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:60px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->output();
    }
}

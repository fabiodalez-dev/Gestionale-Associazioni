<?php

namespace App\Services\SpaziRisorse;

use App\Models\Attrezzatura;
use App\Models\ViaggioMezzo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dati dei mezzi e fogli di viaggio. Ogni operazione blocca la riga del mezzo:
 * un viaggio aperto per volta e chilometri che non tornano indietro valgono
 * anche con due invii insieme.
 */
class ViaggiMezzi
{
    /** @param  array{mezzo: bool, targa?: string|null, chilometri?: int|string|null}  $dati */
    public function aggiornaMezzo(Attrezzatura $attrezzatura, array $dati): void
    {
        DB::transaction(function () use ($attrezzatura, $dati): void {
            $mezzo = $this->blocca($attrezzatura);
            $ultimo = $this->ultimo($mezzo);
            if (! $dati['mezzo']) {
                if ($ultimo !== null && $ultimo->rientrato_il === null) {
                    throw ValidationException::withMessages(['mezzo' => 'Il mezzo è in viaggio: registra prima il rientro.']);
                }
                // Senza targa: può essere stata scritta sulla scheda sbagliata, e quella giusta la rifiuterebbe
                $mezzo->update(['mezzo' => false, 'targa' => null]);

                return;
            }
            if ($mezzo->quantita !== 1) {
                throw ValidationException::withMessages(['mezzo' => 'Un mezzo è un pezzo solo: metti la quantità a 1 e crea una scheda per ogni mezzo.']);
            }
            $km = isset($dati['chilometri']) ? (int) $dati['chilometri'] : $mezzo->chilometri;
            $this->nonIndietro('chilometri', (int) $km, $ultimo?->ultimiKm());
            $mezzo->update(['mezzo' => true, 'targa' => $dati['targa'] ?? null, 'chilometri' => $km]);
        });
    }

    /** @param  array{socio_id?: string|null, autista?: string|null, progetto_id?: string|null, motivo: string, partito_il: string, km_partenza: int|string}  $dati */
    public function parte(Attrezzatura $attrezzatura, array $dati): void
    {
        DB::transaction(function () use ($attrezzatura, $dati): void {
            $mezzo = $this->blocca($attrezzatura);
            if (! $mezzo->mezzo || $mezzo->fermo()) {
                throw ValidationException::withMessages(['partito_il' => $mezzo->mezzo ? 'Il mezzo è fermo: non può partire.' : 'Questo bene non è un mezzo.']);
            }
            $ultimo = $this->ultimo($mezzo);
            if ($ultimo !== null && $ultimo->rientrato_il === null) {
                throw ValidationException::withMessages(['partito_il' => 'Il mezzo è già in viaggio: registra prima il rientro.']);
            }
            if ($mezzo->quantitaInPrestito() > 0) {
                throw ValidationException::withMessages(['partito_il' => 'Il mezzo è in prestito: registra prima la restituzione.']);
            }
            $partito = Carbon::parse($dati['partito_il']);
            if ($ultimo !== null && $partito->lt($ultimo->rientrato_il)) {
                throw ValidationException::withMessages(['partito_il' => 'L\'ultimo rientro è del '.$ultimo->rientrato_il->format('d/m/Y H:i').': la partenza viene dopo.']);
            }
            $this->nonIndietro('km_partenza', (int) $dati['km_partenza'], $mezzo->chilometri);

            $socioId = $dati['socio_id'] ?? null;
            ViaggioMezzo::query()->create([
                'associazione_id' => $mezzo->associazione_id,
                'attrezzatura_id' => $mezzo->id,
                'socio_id' => $socioId,
                'autista' => $socioId === null ? $dati['autista'] ?? null : null,
                'progetto_id' => $dati['progetto_id'] ?? null,
                'motivo' => $dati['motivo'],
                'partito_il' => $partito,
                'km_prima' => $mezzo->chilometri,
                'km_partenza' => (int) $dati['km_partenza'],
            ]);
            $mezzo->update(['chilometri' => (int) $dati['km_partenza']]);
        });
    }

    /**
     * Rientro. Vale anche per un mezzo che nel frattempo è stato fermato.
     *
     * @param  array{rientrato_il: string, km_rientro: int|string}  $dati
     */
    public function rientra(ViaggioMezzo $viaggio, array $dati): void
    {
        DB::transaction(function () use ($viaggio, $dati): void {
            $mezzo = $this->blocca($viaggio->attrezzatura()->firstOrFail());
            $aperto = ViaggioMezzo::query()->lockForUpdate()->findOrFail($viaggio->id);
            if ($aperto->rientrato_il !== null) {
                throw ValidationException::withMessages(['rientrato_il' => 'Il rientro è già registrato.']);
            }
            $rientrato = Carbon::parse($dati['rientrato_il']);
            if ($rientrato->lt($aperto->partito_il)) {
                throw ValidationException::withMessages(['rientrato_il' => 'La partenza è del '.$aperto->partito_il->format('d/m/Y H:i').': il rientro viene dopo.']);
            }
            $this->nonIndietro('km_rientro', (int) $dati['km_rientro'], max($aperto->km_partenza, (int) $mezzo->chilometri));
            $aperto->update(['rientrato_il' => $rientrato, 'km_rientro' => (int) $dati['km_rientro']]);
            $mezzo->update(['chilometri' => (int) $dati['km_rientro']]);
        });
    }

    /** Per correggere un errore si elimina l'ultimo viaggio: i chilometri tornano a quelli di prima. */
    public function elimina(ViaggioMezzo $viaggio): void
    {
        DB::transaction(function () use ($viaggio): void {
            $mezzo = $this->blocca($viaggio->attrezzatura()->firstOrFail());
            $ultimo = $this->ultimo($mezzo);
            if ($ultimo === null || $ultimo->id !== $viaggio->id) {
                throw ValidationException::withMessages(['viaggio' => 'Si elimina solo l\'ultimo viaggio, così i chilometri restano in ordine.']);
            }
            if ($mezzo->chilometri === $ultimo->ultimiKm()) {
                $mezzo->update(['chilometri' => $ultimo->km_prima]);
            }
            $ultimo->delete();
        });
    }

    private function blocca(Attrezzatura $attrezzatura): Attrezzatura
    {
        return Attrezzatura::query()->lockForUpdate()->findOrFail($attrezzatura->id);
    }

    private function ultimo(Attrezzatura $mezzo): ?ViaggioMezzo
    {
        return $mezzo->viaggi()->reorder()->orderByRaw('rientrato_il IS NOT NULL')->orderByDesc('partito_il')->orderByDesc('km_partenza')->orderByDesc('rientrato_il')->orderByDesc('created_at')->first();
    }

    private function nonIndietro(string $campo, int $km, ?int $minimo): void
    {
        if ($minimo !== null && $km < $minimo) {
            throw ValidationException::withMessages([$campo => 'I chilometri non tornano indietro: gli ultimi scritti sono '.number_format($minimo, 0, ',', '.').'.']);
        }
    }
}

<?php

namespace App\Services\Economia;

use App\Models\EstrattoContoRiga;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Estratto conto del socio (issue #61): addebiti, pagamenti e storni in un
 * registro a sola aggiunta. Le righe nascono dalle quote (QuotaObserver),
 * dentro la stessa transazione della modifica; le correzioni sono storni.
 *
 * Le prenotazioni degli eventi non sono ancora collegate (punti aperti
 * dell'issue: prenotazione pagata e poi annullata, prenotazioni senza socio).
 */
class EstrattoContoService
{
    /**
     * Allinea le righe di una quota al suo stato: un addebito con l'importo e
     * il socio attuali, e un pagamento se è pagata. Quello che non torna più
     * (importo o socio cambiati, pagamento annullato, quota eliminata) viene
     * stornato e, se serve, registrato di nuovo. Idempotente.
     */
    public function sincronizzaQuota(Quota $quota, bool $eliminata = false, ?string $registratoDa = null): void
    {
        DB::transaction(function () use ($quota, $eliminata, $registratoDa): void {
            $attive = $this->righeAttiveDi($quota);
            $importo = round((float) $quota->importo, 2);

            // Addebito
            $addebito = $attive->firstWhere('tipo', EstrattoContoRiga::TIPO_ADDEBITO);
            $addebitoValido = ! $eliminata && $importo > 0;

            if ($addebito !== null && (! $addebitoValido || ! $this->coincide($addebito, $quota, $importo))) {
                $this->registraStorno($addebito, $this->motivoAutomatico($quota, $addebito, $eliminata), $registratoDa);
                $addebito = null;
            }

            if ($addebito === null && $addebitoValido) {
                $this->nuovaRiga($quota, EstrattoContoRiga::TIPO_ADDEBITO, $importo, $registratoDa);
            }

            // Pagamento
            $pagamento = $attive->firstWhere('tipo', EstrattoContoRiga::TIPO_PAGAMENTO);
            $pagamentoValido = $addebitoValido && $quota->isPagata();

            if ($pagamento !== null && (! $pagamentoValido || ! $this->coincide($pagamento, $quota, -$importo))) {
                $this->registraStorno($pagamento, $this->motivoAutomatico($quota, $pagamento, $eliminata), $registratoDa);
                $pagamento = null;
            }

            if ($pagamento === null && $pagamentoValido) {
                $this->nuovaRiga($quota, EstrattoContoRiga::TIPO_PAGAMENTO, -$importo, $registratoDa);
            }
        });
    }

    /**
     * Storno manuale di una riga con motivo obbligatorio. Uno storno non si
     * storna e una riga si storna una volta sola.
     */
    public function storna(EstrattoContoRiga $riga, string $motivo, ?Utente $utente = null): EstrattoContoRiga
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw new InvalidArgumentException('Il motivo dello storno è obbligatorio.');
        }

        return DB::transaction(function () use ($riga, $motivo, $utente): EstrattoContoRiga {
            $bloccata = EstrattoContoRiga::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($riga->id);

            if ($bloccata->isStorno()) {
                throw new InvalidArgumentException('Uno storno non si può stornare.');
            }

            if (EstrattoContoRiga::query()->withoutGlobalScopes()->where('storno_di_id', $bloccata->id)->exists()) {
                throw new InvalidArgumentException('Questa riga è già stata stornata.');
            }

            return $this->registraStorno($bloccata, $motivo, $utente?->id);
        });
    }

    /**
     * Saldo del socio: positivo = deve pagare, negativo = a credito.
     *
     * @api usato dalla scheda soci.partials.estratto-conto
     */
    public function saldo(Socio $socio): float
    {
        return round((float) EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('socio_id', $socio->id)
            ->sum('importo'), 2);
    }

    /**
     * @return Collection<int, EstrattoContoRiga>
     */
    public function righe(Socio $socio): Collection
    {
        return EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('socio_id', $socio->id)
            ->with(['storno', 'stornoDi'])
            ->orderBy('data')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, EstrattoContoRiga>
     */
    private function righeAttiveDi(Quota $quota): Collection
    {
        return EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('origine_type', $quota->getMorphClass())
            ->where('origine_id', $quota->getKey())
            ->attive()
            ->lockForUpdate()
            ->get();
    }

    private function coincide(EstrattoContoRiga $riga, Quota $quota, float $importo): bool
    {
        return $riga->socio_id === $quota->socio_id && round((float) $riga->importo, 2) === round($importo, 2);
    }

    private function nuovaRiga(Quota $quota, string $tipo, float $importo, ?string $registratoDa): EstrattoContoRiga
    {
        $socio = Socio::query()->withoutGlobalScopes()->withTrashed()->find($quota->socio_id);

        return EstrattoContoRiga::query()->create([
            'associazione_id' => $quota->associazione_id,
            'socio_id' => $quota->socio_id,
            'sede_id' => $socio?->sede_id,
            'tipo' => $tipo,
            'importo' => $importo,
            'data' => $tipo === EstrattoContoRiga::TIPO_PAGAMENTO
                ? ($quota->data_pagamento ?? now())->toDateString()
                : now()->toDateString(),
            'descrizione' => $tipo === EstrattoContoRiga::TIPO_PAGAMENTO
                ? "Pagamento quota {$quota->anno}"
                : "Quota {$quota->anno}".($quota->tipo ? " ({$quota->tipo})" : ''),
            'metodo' => $tipo === EstrattoContoRiga::TIPO_PAGAMENTO ? $quota->metodo_pagamento : null,
            'origine_type' => $quota->getMorphClass(),
            'origine_id' => $quota->getKey(),
            'progressivo' => $this->prossimoProgressivo($quota->getMorphClass(), (string) $quota->getKey(), $tipo),
            'registrato_da' => $registratoDa ?? auth()->id(),
        ]);
    }

    private function registraStorno(EstrattoContoRiga $riga, string $motivo, ?string $registratoDa): EstrattoContoRiga
    {
        return EstrattoContoRiga::query()->create([
            'associazione_id' => $riga->associazione_id,
            'socio_id' => $riga->socio_id,
            'sede_id' => $riga->sede_id,
            'tipo' => EstrattoContoRiga::TIPO_STORNO,
            'importo' => -1 * (float) $riga->importo,
            'data' => now()->toDateString(),
            'descrizione' => 'Storno: '.$motivo,
            'metodo' => null,
            'origine_type' => $riga->origine_type,
            'origine_id' => $riga->origine_id,
            'progressivo' => $riga->origine_type !== null
                ? $this->prossimoProgressivo($riga->origine_type, (string) $riga->origine_id, EstrattoContoRiga::TIPO_STORNO)
                : 1,
            'storno_di_id' => $riga->id,
            'registrato_da' => $registratoDa ?? auth()->id(),
        ]);
    }

    private function prossimoProgressivo(string $tipoOrigine, string $idOrigine, string $tipo): int
    {
        return 1 + (int) EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('origine_type', $tipoOrigine)
            ->where('origine_id', $idOrigine)
            ->where('tipo', $tipo)
            ->max('progressivo');
    }

    private function motivoAutomatico(Quota $quota, EstrattoContoRiga $riga, bool $eliminata): string
    {
        if ($eliminata) {
            return "quota {$quota->anno} eliminata";
        }

        if ($riga->socio_id !== $quota->socio_id) {
            return "quota {$quota->anno} spostata su un altro socio";
        }

        if ($riga->tipo === EstrattoContoRiga::TIPO_PAGAMENTO && ! $quota->isPagata()) {
            return "pagamento della quota {$quota->anno} annullato";
        }

        return "importo della quota {$quota->anno} cambiato in € ".number_format((float) $quota->importo, 2, ',', '.');
    }
}

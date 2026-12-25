<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\Movimento;
use App\Models\MovimentoRicorrente;
use App\Models\PropostaMovimento;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Prepara le date dei movimenti ricorrenti e le registra in prima nota. La
 * voce ricorda la prossima data: due esecuzioni non preparano due volte la
 * stessa, e una saltata si recupera alla successiva.
 */
class MovimentiRicorrenti
{
    /** Se il comando resta fermo a lungo si recupera al massimo un anno. */
    private const MESI_ARRETRATI = 12;

    /** Fino a tanti giorni di distanza un movimento uguale può essere proprio quello atteso. */
    private const GIORNI_SIMILE = 7;

    public function __construct(private readonly PrimaNotaService $primaNota) {}

    /** @return array{proposte: int, registrate: int} */
    public function prepara(): array
    {
        $esito = ['proposte' => 0, 'registrate' => 0];
        $voci = MovimentoRicorrente::query()->withoutGlobalScopes()->where('attivo', true)
            ->whereDate('prossima', '<=', $this->oggi())
            ->where(fn ($q) => $q->whereNull('fino_al')->orWhereColumn('prossima', '<=', 'fino_al'))
            ->whereIn('associazione_id', Associazione::query()->where('attiva', true)->select('id'));

        foreach ($voci->orderBy('id')->pluck('id') as $id) {
            try {
                $fatte = $this->preparaVoce($id);
                $esito['proposte'] += $fatte['proposte'];
                $esito['registrate'] += $fatte['registrate'];
            } catch (Throwable $e) {
                // Una voce che non va non ferma le altre associazioni
                report($e);
            }
        }

        return $esito;
    }

    /**
     * Date di una voce arrivate fino a oggi.
     *
     * @return array{proposte: int, registrate: int}
     */
    public function preparaVoce(string $id): array
    {
        [$proposte, $automatico] = DB::transaction(function () use ($id): array {
            $voce = MovimentoRicorrente::query()->withoutGlobalScopes()->lockForUpdate()->find($id);
            if ($voce === null || ! $voce->attivo) {
                return [[], false];
            }
            $oggi = $this->oggi();
            $limite = now('Europe/Rome')->subMonths(self::MESI_ARRETRATI)->toDateString();
            $nuove = [];
            $data = Carbon::parse($voce->prossima);
            while ($data->toDateString() <= $oggi && ($voce->fino_al === null || $data->lte($voce->fino_al))) {
                $giorno = $data->toDateString();
                if ($giorno >= $limite && ! PropostaMovimento::query()->withoutGlobalScopes()->where('ricorrente_id', $voce->id)->whereDate('data', $giorno)->exists()) {
                    $nuove[] = PropostaMovimento::create(['associazione_id' => $voce->associazione_id, 'ricorrente_id' => $voce->id, 'data' => $giorno]);
                }
                $data = $voce->dopo($data);
            }
            // Il registro delle modifiche tiene ciò che cambia una persona, non il calendario
            $voce->prossima = $data;
            $voce->saveQuietly();

            return [$nuove, $voce->automatico];
        });

        $registrate = 0;
        foreach ($automatico ? $proposte : [] as $proposta) {
            if ($this->simile($proposta) !== null) {
                continue; // Forse è già stato scritto a mano o dalla banca: decide una persona
            }
            try {
                $this->registra($proposta, $proposta->data->toDateString(), null, null);
                $registrate++;
            } catch (ValidationException) {
                // Esercizio chiuso: resta da registrare e decide una persona
            }
        }

        return ['proposte' => count($proposte), 'registrate' => $registrate];
    }

    /**
     * Registra la data in prima nota, una volta sola anche con due clic.
     *
     * @param  string|null  $importo  vuoto = quello della voce
     * @param  string|null  $metodo  usato se la voce non ne ha uno
     */
    public function registra(PropostaMovimento $proposta, string $data, ?string $importo, ?string $utenteId, ?string $metodo = null): Movimento
    {
        return DB::transaction(function () use ($proposta, $data, $importo, $utenteId, $metodo): Movimento {
            $proposta = $this->aperta($proposta);
            $voce = MovimentoRicorrente::query()->withoutGlobalScopes()->findOrFail($proposta->ricorrente_id);
            $movimento = $this->primaNota->registraRicorrente($voce, $data, $importo ?? (string) $voce->importo, $voce->metodo ?: $metodo, $utenteId);
            $proposta->update(['stato' => PropostaMovimento::REGISTRATA, 'movimento_id' => $movimento->id]);

            return $movimento;
        });
    }

    /**
     * Movimento uguale e vicino già in prima nota, che non viene da una voce
     * ricorrente né da una quota o una fattura. Solo della stessa sede o di
     * tutta l'associazione: chi vede la voce può vedere anche il movimento.
     */
    public function simile(PropostaMovimento $proposta): ?Movimento
    {
        $voce = MovimentoRicorrente::query()->withoutGlobalScopes()->findOrFail($proposta->ricorrente_id);

        return Movimento::query()->withoutGlobalScopes()->where('associazione_id', $voce->associazione_id)
            ->where('tipo', $voce->tipo)->where('importo', $voce->importo)->whereNull('origine_type')
            ->where(fn ($q) => $q->whereNull('sede_id')->when($voce->sede_id, fn ($q, string $sede) => $q->orWhere('sede_id', $sede)))
            ->whereDate('data', '>=', $proposta->data->copy()->subDays(self::GIORNI_SIMILE))
            ->whereDate('data', '<=', $proposta->data->copy()->addDays(self::GIORNI_SIMILE))
            ->whereNotIn('id', PropostaMovimento::query()->withoutGlobalScopes()->whereNotNull('movimento_id')->select('movimento_id'))
            ->orderBy('data')->first();
    }

    public function salta(PropostaMovimento $proposta): void
    {
        DB::transaction(fn () => $this->aperta($proposta)->update(['stato' => PropostaMovimento::SALTATA]));
    }

    /** La proposta bloccata, se nessuno l'ha già trattata. */
    private function aperta(PropostaMovimento $proposta): PropostaMovimento
    {
        $bloccata = PropostaMovimento::query()->withoutGlobalScopes()->whereKey($proposta->id)->lockForUpdate()->firstOrFail();
        if ($bloccata->stato !== PropostaMovimento::DA_REGISTRARE) {
            throw ValidationException::withMessages(['proposta' => 'Questa data è già stata registrata o saltata.']);
        }

        return $bloccata;
    }

    private function oggi(): string
    {
        return now('Europe/Rome')->toDateString();
    }
}

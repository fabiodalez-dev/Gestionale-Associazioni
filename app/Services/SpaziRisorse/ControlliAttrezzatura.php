<?php

namespace App\Services\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\ControlloAttrezzatura;
use App\Models\InterventoAttrezzatura;
use App\Models\Movimento;
use App\Models\Utente;
use App\Notifications\SpaziRisorse\ControlliInScadenzaNotification;
use App\Services\Economia\PrimaNotaService;
use App\Support\Media\CaricaAllegato;
use App\Support\PerimetroSedi;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Controlli e interventi delle attrezzature: prossima data, uscita in prima
 * nota e promemoria.
 */
class ControlliAttrezzatura
{
    public function __construct(private readonly PrimaNotaService $primaNota) {}

    /**
     * Registra un intervento. Con un controllo ne sposta la prossima data; con
     * un metodo di pagamento crea anche l'uscita. O tutto o niente.
     *
     * @param  array{controllo_id?: string|null, descrizione?: string|null, data: string, costo?: string|null, nota?: string|null, prossima_data?: string|null, metodo?: string|null, pagato_il?: string|null}  $dati
     */
    public function registra(Attrezzatura $attrezzatura, array $dati, ?UploadedFile $file, Utente $utente): InterventoAttrezzatura
    {
        return DB::transaction(function () use ($attrezzatura, $dati, $file, $utente): InterventoAttrezzatura {
            // Un intervento alla volta per bene: due invii insieme non fanno un doppione
            Attrezzatura::query()->whereKey($attrezzatura->id)->lockForUpdate()->firstOrFail();
            $controllo = empty($dati['controllo_id']) ? null
                : ControlloAttrezzatura::query()->where('attrezzatura_id', $attrezzatura->id)->lockForUpdate()->findOrFail($dati['controllo_id']);
            $descrizione = $controllo->tipo ?? (string) ($dati['descrizione'] ?? '');

            $doppio = InterventoAttrezzatura::query()->where('attrezzatura_id', $attrezzatura->id)->whereDate('data', $dati['data'])
                ->when($controllo === null, fn ($q) => $q->whereNull('controllo_id')->where('descrizione', $descrizione), fn ($q) => $q->where('controllo_id', $controllo?->id))
                ->exists();
            if ($doppio) {
                throw ValidationException::withMessages(['data' => "«{$descrizione}» è già registrato con questa data."]);
            }

            $date = $controllo === null ? [] : $this->spostaData($controllo, $dati['data'], $dati['prossima_data'] ?? null);
            $intervento = InterventoAttrezzatura::query()->create($date + [
                'associazione_id' => $attrezzatura->associazione_id,
                'attrezzatura_id' => $attrezzatura->id,
                'controllo_id' => $controllo?->id,
                'descrizione' => $descrizione,
                'data' => $dati['data'],
                'costo' => $dati['costo'] ?? null,
                'nota' => $dati['nota'] ?? null,
                'registrato_da' => $utente->nome_completo,
            ]);
            if (! empty($dati['metodo'])) {
                $this->registraUscita($intervento, $dati['metodo'], $dati['pagato_il'] ?? null, $utente);
            }
            if ($file !== null) {
                CaricaAllegato::su($intervento, $file, $utente->id);
            }

            return $intervento;
        });
    }

    /** Uscita in prima nota dal costo. False se c'è già. */
    public function registraUscita(InterventoAttrezzatura $intervento, string $metodo, ?string $pagatoIl, Utente $utente): bool
    {
        return DB::transaction(function () use ($intervento, $metodo, $pagatoIl, $utente): bool {
            $bloccato = InterventoAttrezzatura::query()->lockForUpdate()->findOrFail($intervento->id);
            if ((float) $bloccato->costo <= 0) {
                throw ValidationException::withMessages(['costo' => 'Senza un costo non c\'è un\'uscita da registrare.']);
            }
            if ($bloccato->movimento()->exists()) {
                return false;
            }
            // Chi è limitato a una sede scrive solo nei conti della sua
            if (! PerimetroSedi::puoModificare($utente, new Movimento(['sede_id' => $bloccato->attrezzatura?->sedeId()]))) {
                throw ValidationException::withMessages(['metodo' => 'Il bene non è in uno spazio della tua sede: l\'uscita la registra chi vede tutta l\'associazione.']);
            }
            $this->primaNota->registraDocumento($bloccato, [
                'associazione_id' => $bloccato->associazione_id,
                'tipo' => Movimento::TIPO_USCITA,
                'importo' => (float) $bloccato->costo,
                'data' => $pagatoIl ?? $bloccato->data->toDateString(),
                'categoria_id' => $this->primaNota->categoria($bloccato->associazione_id, PrimaNotaService::CATEGORIA_ATTREZZATURE, Movimento::TIPO_USCITA)?->id,
                'descrizione' => $bloccato->descrizione.' — '.$bloccato->attrezzatura?->nome,
                'metodo' => $metodo,
                'registrato_da' => $utente->id,
            ]);

            return true;
        });
    }

    /** Elimina l'intervento con la sua uscita e rimette la data che c'era. */
    public function elimina(InterventoAttrezzatura $intervento): void
    {
        DB::transaction(function () use ($intervento): void {
            $bloccato = InterventoAttrezzatura::query()->lockForUpdate()->findOrFail($intervento->id);
            $this->primaNota->annullaDocumento($bloccato);
            $controllo = ControlloAttrezzatura::query()->lockForUpdate()->find($bloccato->controllo_id);
            if ($controllo !== null && ($bloccato->scadenza_precedente ?? $bloccato->prossima_data) !== null) {
                $this->rimettiData($controllo, $bloccato);
            }
            $bloccato->delete();
        });
    }

    /**
     * La data di prima passa all'intervento registrato dopo, se c'è: tornerà
     * sul controllo quando si elimina anche quello.
     */
    private function rimettiData(ControlloAttrezzatura $controllo, InterventoAttrezzatura $eliminato): void
    {
        $messa = $eliminato->prossima_data?->toDateString();
        $dopo = InterventoAttrezzatura::query()->where('controllo_id', $controllo->id)->whereKeyNot($eliminato->id)
            ->orderBy('created_at')->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (InterventoAttrezzatura $i) => [(string) $i->created_at, $i->id] > [(string) $eliminato->created_at, $eliminato->id]);
        // Senza una data da spostare, anche un intervento che non l'ha mossa conta come fatto
        $seguente = $dopo->first(fn (InterventoAttrezzatura $i) => $messa === null || ($i->scadenza_precedente ?? $i->prossima_data) !== null);
        if ($seguente !== null) {
            // Se nel mezzo la data è stata cambiata a mano, resta quella
            if ($seguente->scadenza_precedente?->toDateString() === $messa) {
                $seguente->update(['scadenza_precedente' => $eliminato->scadenza_precedente]);
            }

            return;
        }
        // Solo se la data è ancora quella messa da questo intervento
        if ($controllo->prossima_data?->toDateString() !== $messa) {
            return;
        }
        $controllo->update(['prossima_data' => $eliminato->scadenza_precedente]);
        // Uno che non spostava la data perché ce n'era già una più avanti ora può farlo
        $resta = $dopo->sortByDesc('data')->first();
        $resta?->update($this->spostaData($controllo, $resta->data->toDateString(), null));
    }

    /**
     * Promemoria del giorno agli amministratori: un messaggio per
     * associazione, una volta sola per ogni data.
     */
    public function promemoria(): int
    {
        $oggi = CarbonImmutable::parse(now('Europe/Rome')->toDateString());

        return ControlloAttrezzatura::allTenants()->daFare()
            ->whereNotNull('promemoria_giorni')->whereNull('promemoria_inviato_at')
            ->with(['attrezzatura', 'associazione'])->orderBy('prossima_data')->get()
            ->filter(fn (ControlloAttrezzatura $c) => $c->prossima_data !== null && $c->prossima_data->toDateString() <= $oggi->addDays((int) $c->promemoria_giorni)->toDateString())
            ->groupBy('associazione_id')
            ->sum(function (Collection $controlli): int {
                // Un errore in un'associazione non ferma le altre
                try {
                    return $this->avvisa($controlli->first()?->associazione, $controlli);
                } catch (\Throwable $e) {
                    report($e);

                    return 0;
                }
            });
    }

    /** @param  Collection<int, ControlloAttrezzatura>  $controlli */
    private function avvisa(?Associazione $associazione, Collection $controlli): int
    {
        if ($associazione === null || ! $associazione->attiva) {
            return 0;
        }
        $destinatari = Utente::query()->where('associazione_id', $associazione->id)->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)->where('attivo', true)->get();
        if ($destinatari->isEmpty()) {
            return 0;
        }
        // Ogni riga si prende una volta sola, anche con due giri insieme
        $presi = $controlli->filter(fn (ControlloAttrezzatura $c) => ControlloAttrezzatura::allTenants()->whereKey($c->id)
            ->whereNull('promemoria_inviato_at')->toBase()->update(['promemoria_inviato_at' => now()]) === 1);
        if ($presi->isNotEmpty()) {
            Notification::send($destinatari, new ControlliInScadenzaNotification($associazione, $presi->map(fn (ControlloAttrezzatura $c) => [
                'bene' => (string) $c->attrezzatura?->nome,
                'tipo' => $c->tipo,
                'data' => (string) $c->prossima_data?->format('d/m/Y'),
            ])->values()->all()));
        }

        return $presi->count();
    }

    /**
     * Prossima data dopo un intervento: quella scritta, oppure la data
     * dell'intervento più i mesi. Un intervento vecchio non la riporta indietro.
     *
     * @return array{scadenza_precedente: string|null, prossima_data: string|null}
     */
    private function spostaData(ControlloAttrezzatura $controllo, string $fatto, ?string $scelta): array
    {
        $prima = $controllo->prossima_data?->toDateString();
        $dopo = $scelta ?? ($controllo->ogni_mesi === null ? null : Carbon::parse($fatto)->addMonthsNoOverflow($controllo->ogni_mesi)->toDateString());
        if ($scelta === null && $dopo !== null && $prima !== null && $dopo <= $prima) {
            return ['scadenza_precedente' => null, 'prossima_data' => null];
        }
        $controllo->update(['prossima_data' => $dopo]);

        return ['scadenza_precedente' => $prima, 'prossima_data' => $dopo];
    }
}

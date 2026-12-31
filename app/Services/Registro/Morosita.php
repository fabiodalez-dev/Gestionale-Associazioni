<?php

namespace App\Services\Registro;

use App\Models\AddebitoSepa;
use App\Models\Associazione;
use App\Models\Cessazione;
use App\Models\Lettera;
use App\Models\PromemoriaInviato;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Registro\PreavvisoDecadenzaNotification;
use App\Services\Economia\SollecitoQuoteService;
use App\Services\Lettere\LettereService;
use App\Services\Pagamenti\PaymentService;
use App\Settings\MorositaSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Decadenza per morosità, un passo alla volta: sollecito, preavviso con un
 * termine, delibera del direttivo, cessazioni. Nessun passo parte da solo e
 * chi paga esce dall'elenco.
 */
class Morosita
{
    public function __construct(
        private readonly CessazioneService $cessazioni,
        private readonly LettereService $lettere,
        private readonly PaymentService $pagamenti,
    ) {}

    /**
     * Quote scadute da abbastanza giorni, già sollecitate (per email o con
     * una lettera), senza preavviso.
     *
     * @return Collection<int, Quota>
     */
    public function daAvvisare(MorositaSettings $regole): Collection
    {
        return $this->morose()->whereNull('preavviso_decadenza_il')
            ->whereDate('data_scadenza', '<', $this->oggi()->subDays($regole->giorni_ritardo))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from((new PromemoriaInviato)->getTable())
                // Il sollecito di questa quota, o una lettera per quelle dell'anno
                ->where(fn ($r) => $r->whereColumn('promemoria_inviati.riferimento_id', 'quote.id')->orWhere(fn ($l) => $l->whereNull('promemoria_inviati.riferimento_id')
                    ->whereColumn('promemoria_inviati.socio_id', 'quote.socio_id')->whereColumn('promemoria_inviati.step', 'quote.anno')))
                ->where('promemoria_inviati.tipo', SollecitoQuoteService::TIPO_SOLLECITO_QUOTA))
            ->get();
    }

    /**
     * Quote con il preavviso già partito, prima quelle con il termine passato.
     *
     * @return Collection<int, Quota>
     */
    public function avvisate(): Collection
    {
        return $this->morose()->whereNotNull('preavviso_decadenza_il')->reorder('preavviso_decadenza_entro')->orderBy('id')->get();
    }

    public static function termineScaduto(Quota $quota): bool
    {
        return $quota->preavviso_decadenza_entro !== null && $quota->preavviso_decadenza_entro->toDateString() < now('Europe/Rome')->toDateString();
    }

    /**
     * Manda il preavviso: per email a chi la riceve (al tutore per i
     * minorenni), per lettera agli altri.
     *
     * @param  list<string>  $quote
     * @return array{email: int, lettere: list<Lettera>}
     */
    public function avvisa(Associazione $associazione, array $quote, Utente $utente): array
    {
        $regole = $associazione->impostazioni(MorositaSettings::class);

        return DB::transaction(function () use ($associazione, $regole, $quote, $utente): array {
            Quota::query()->whereKey($quote)->orderBy('id')->lockForUpdate()->get(['id']);
            // Riletto sotto blocco: chi ha pagato o è già stato avvisato non c'è più
            $scelte = $this->daAvvisare($regole)->whereIn('id', $quote);
            if ($scelte->isEmpty()) {
                throw ValidationException::withMessages(['quote' => 'Scegli almeno una quota ancora da avvisare.']);
            }
            $entro = $this->oggi()->addDays($regole->giorni_termine);
            $email = 0;
            $suCarta = [];
            foreach ($scelte as $quota) {
                $quota->update(['preavviso_decadenza_il' => $this->oggi(), 'preavviso_decadenza_entro' => $entro]);
                /** @var Socio $socio */
                $socio = $quota->socio;
                $minore = $socio->isMinorenne();
                $indirizzo = $minore ? $socio->tutore_email : $socio->email;
                if (blank($indirizzo) || $socio->email_opt_out || (! $minore && $socio->emailNonFunziona())) {
                    $suCarta[] = $quota;

                    continue;
                }
                $testo = strtr($regole->testo, [
                    '{NOME}' => $socio->nome, '{COGNOME}' => $socio->cognome, '{ANNO_QUOTA}' => $quota->annoScritto(),
                    '{IMPORTO}' => number_format((float) $quota->importo, 2, ',', '.').' €', '{TERMINE}' => $entro->format('d/m/Y'),
                ]);
                if (! $quota->hasValidPaymentToken()) {
                    $this->pagamenti->generatePaymentToken($quota, 24 * ($regole->giorni_termine + 1));
                } elseif ($quota->payment_token_expires?->lt($entro->copy()->addDay())) {
                    // Il link già mandato resta lo stesso, ma vale fino al termine
                    $quota->forceFill(['payment_token_expires' => $entro->copy()->addDay()])->save();
                }
                $avviso = (new PreavvisoDecadenzaNotification($quota, $testo, $this->pagamenti->paymentUrl($quota)))->afterCommit();
                $minore ? Notification::route('mail', $indirizzo)->notify($avviso) : $socio->notify($avviso);
                $email++;
            }

            return ['email' => $email, 'lettere' => $this->lettere($associazione, $regole, $suCarta, $entro->format('d/m/Y'), $utente)];
        });
    }

    /** Toglie il preavviso: per esempio dopo un accordo con il socio. */
    public function ritira(Quota $quota): void
    {
        $quota->update(['preavviso_decadenza_il' => null, 'preavviso_decadenza_entro' => null]);
    }

    /**
     * Registra le cessazioni deliberate dal direttivo, tutte o nessuna.
     *
     * @param  list<string>  $quote
     * @param  array{data: string, delibera_numero: string, delibera_data: string}  $delibera
     */
    public function delibera(array $quote, array $delibera, Utente $utente): int
    {
        return DB::transaction(function () use ($quote, $delibera, $utente): int {
            Quota::query()->whereKey($quote)->orderBy('id')->lockForUpdate()->get(['id']);
            $scelte = $this->avvisate()->whereIn('id', $quote)->filter(fn (Quota $q) => self::termineScaduto($q));
            if ($scelte->count() !== count(array_unique($quote))) {
                throw ValidationException::withMessages(['quote' => 'L\'elenco è cambiato: qualcuno ha pagato o il termine non è ancora passato. Ricontrolla e conferma di nuovo.']);
            }
            foreach ($scelte->groupBy('socio_id') as $diSocio) {
                $ultimo = $diSocio->max(fn (Quota $q) => $q->preavviso_decadenza_entro?->toDateString());
                if ($delibera['delibera_data'] <= (string) $ultimo) {
                    throw ValidationException::withMessages(['delibera_data' => 'La delibera deve essere successiva al termine del preavviso.']);
                }
                /** @var Socio $socio */
                $socio = Socio::query()->lockForUpdate()->findOrFail($diSocio->firstOrFail()->socio_id);
                $this->cessazioni->registra($socio, $utente, $delibera + [
                    'tipo' => Cessazione::TIPO_DECADENZA,
                    'motivo' => 'Mancato pagamento della quota '.$diSocio->pluck('anno')->unique()->sort()->implode(', '),
                ]);
            }

            return $scelte->pluck('socio_id')->unique()->count();
        });
    }

    /**
     * Quote sociali non pagate di soci ancora in carica, tranne quelle in un
     * addebito SEPA di cui si aspetta l'esito.
     *
     * @return Builder<Quota>
     */
    private function morose(): Builder
    {
        return Quota::query()->associative()->with('socio')->whereNull('data_pagamento')->where('importo', '>', 0)
            ->whereHas('socio', fn (Builder $q) => $q->whereIn('stato', [Socio::STATO_ATTIVO, Socio::STATO_SOSPESO]))
            ->whereNotIn('id', AddebitoSepa::query()->whereNotNull('quota_id')->where('esito', AddebitoSepa::ESITO_IN_CORSO)->select('quota_id'))
            ->orderBy('data_scadenza')->orderBy('id');
    }

    /**
     * Una lettera per anno, perché l'anno sta nel testo comune.
     *
     * @param  list<Quota>  $quote
     * @return list<Lettera>
     */
    private function lettere(Associazione $associazione, MorositaSettings $regole, array $quote, string $entro, Utente $utente): array
    {
        return collect($quote)->groupBy('anno')->sortKeys()->map(function ($dellAnno, int $anno) use ($associazione, $regole, $entro, $utente): Lettera {
            $perSocio = $dellAnno->groupBy('socio_id');
            $scritto = $dellAnno->firstOrFail()->annoScritto();

            return $this->lettere->crea(
                $associazione,
                "Quota {$scritto} non pagata: preavviso di decadenza da socio",
                strtr($regole->testo, ['{ANNO_QUOTA}' => $scritto, '{TERMINE}' => $entro])."\n\n{BONIFICO}",
                $dellAnno->map(fn (Quota $q) => $q->socio)->filter()->unique('id')->values(),
                false,
                $utente->id,
                $perSocio->map(fn ($righe) => number_format((float) $righe->sum('importo'), 2, '.', ''))->all(),
                $perSocio->filter(fn ($righe) => $righe->count() === 1)->map(fn ($righe) => (string) $righe->firstOrFail()->id)->all(),
            );
        })->values()->all();
    }

    private function oggi(): Carbon
    {
        return Carbon::now('Europe/Rome')->startOfDay();
    }
}

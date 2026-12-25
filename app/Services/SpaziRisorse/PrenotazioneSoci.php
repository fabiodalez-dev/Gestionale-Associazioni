<?php

namespace App\Services\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\PrenotazioneSpazio;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Spazio;
use App\Notifications\SpaziRisorse\PrenotazioneSpazioNotification;
use App\Services\Asd\QuoteAttivitaSportive;
use App\Services\Pagamenti\PaymentService;
use App\Support\OraItaliana;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Prenotazione degli spazi da parte dei soci: orari liberi secondo le regole
 * dello spazio, prenotazione, quota da pagare, annullo e orari liberati.
 * Gli orari sono quelli dell'orologio in Italia, come li scrive la segreteria.
 */
class PrenotazioneSoci
{
    public function __construct(
        private readonly DisponibilitaSpazio $disponibilita,
        private readonly QuoteAttivitaSportive $quote,
        private readonly PaymentService $pagamenti,
    ) {}

    /**
     * Spazi che i soci possono prenotare.
     *
     * @return Builder<Spazio>
     */
    public function spazi(Associazione $associazione): Builder
    {
        return Spazio::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)
            ->where('attivo', true)->where('prenotabile_soci', true)->orderBy('nome');
    }

    /** Ora dell'orologio in Italia, confrontabile con gli orari salvati. */
    public function adesso(): CarbonImmutable
    {
        return OraItaliana::adesso();
    }

    /**
     * Orari della settimana che contiene $giorno, dal lunedì. Un orario è
     * libero se è futuro, entro l'anticipo massimo e senza prenotazioni o
     * eventi; nei giorni di chiusura c'è solo il motivo.
     *
     * @return array<string, array{chiuso: ?string, fasce: list<array{dal: CarbonImmutable, al: CarbonImmutable, libera: bool}>}>
     */
    public function settimana(Spazio $spazio, CarbonImmutable $giorno): array
    {
        $lunedi = $giorno->startOfWeek(CarbonImmutable::MONDAY);
        $fine = $lunedi->addWeek();
        $adesso = $this->adesso();
        $limite = $adesso->startOfDay()->addDays($spazio->soci_anticipo_giorni + 1);
        $chiusi = $this->disponibilita->giorniChiusi($spazio, $lunedi, $fine->subDay());

        $occupati = PrenotazioneSpazio::query()->withoutGlobalScopes()->inConflittoCon($spazio->id, $lunedi, $fine)->get(['dal', 'al'])
            ->map(fn (PrenotazioneSpazio $p): array => [$p->dal, $p->al]);
        // Un evento senza ora di fine occupa almeno l'orario in cui comincia
        $eventi = Evento::query()->withoutGlobalScopes()->whereNull('deleted_at')->nonAnnullati()->where('spazio_id', $spazio->id)->where('data_evento', '<', $fine)
            ->where(fn (Builder $q) => $q->where('data_fine', '>', $lunedi)->orWhere('data_evento', '>=', $lunedi))
            ->get(['data_evento', 'data_fine'])
            ->map(fn (Evento $e): array => [$e->data_evento, $e->data_fine?->gt($e->data_evento) ? $e->data_fine : $e->data_evento->copy()->addMinute()]);
        $occupati = $occupati->concat($eventi);

        $giorni = [];
        for ($data = $lunedi; $data->lt($fine); $data = $data->addDay()) {
            $chiave = $data->toDateString();
            $giorni[$chiave] = ['chiuso' => $chiusi[$chiave] ?? null, 'fasce' => []];
            $previsto = blank($spazio->soci_giorni) || in_array($data->dayOfWeekIso, $spazio->soci_giorni, true);
            if (isset($chiusi[$chiave]) || ! $previsto || blank($spazio->soci_dalle) || blank($spazio->soci_alle) || $spazio->soci_durata < 1) {
                continue;
            }
            $apertura = $data->setTimeFromTimeString($spazio->soci_dalle);
            $chiusura = $data->setTimeFromTimeString($spazio->soci_alle);
            // Le 00:00 di chiusura sono la mezzanotte dopo
            $chiusura = $chiusura->gt($apertura) ? $chiusura : $chiusura->addDay();
            for ($dal = $apertura; ($al = $dal->addMinutes($spazio->soci_durata))->lte($chiusura); $dal = $al) {
                $giorni[$chiave]['fasce'][] = ['dal' => $dal, 'al' => $al, 'libera' => $dal->gt($adesso) && $dal->lt($limite)
                    && ! $occupati->contains(fn (array $o): bool => $o[0]->lt($al) && $o[1]->gt($dal))];
            }
        }

        return $giorni;
    }

    /**
     * Prenota l'orario che comincia a $inizio. Lo spazio bloccato mette in
     * fila le richieste: di due soci sullo stesso orario ne passa uno solo.
     *
     * @throws ValidationException
     */
    public function prenota(Spazio $spazio, Socio $socio, CarbonImmutable $inizio): PrenotazioneSpazio
    {
        return DB::transaction(function () use ($spazio, $socio, $inizio): PrenotazioneSpazio {
            $spazio = $this->blocca($spazio->id);
            if (! $socio->isAttivo()) {
                $this->rifiuta('Per prenotare serve un\'iscrizione attiva: scrivi alla segreteria.');
            }
            if (! $spazio->attivo || ! $spazio->prenotabile_soci) {
                $this->rifiuta('Questo spazio non si può più prenotare.');
            }
            $fascia = collect($this->settimana($spazio, $inizio)[$inizio->toDateString()]['fasce'])
                ->first(fn (array $f): bool => $f['libera'] && $f['dal']->equalTo($inizio));
            if ($fascia === null) {
                $this->rifiuta('Questo orario non è più libero: scegline un altro.');
            }
            $lunedi = $inizio->startOfWeek(CarbonImmutable::MONDAY);
            if ($spazio->soci_max_settimana !== null && $this->occupate($spazio)->where('socio_id', $socio->id)
                ->where('dal', '>=', $lunedi)->where('dal', '<', $lunedi->addWeek())->count() >= $spazio->soci_max_settimana) {
                $this->rifiuta("In una settimana puoi prenotare questo spazio al massimo {$spazio->soci_max_settimana} volte.");
            }

            $prenotazione = PrenotazioneSpazio::query()->create([
                'associazione_id' => $spazio->associazione_id,
                'spazio_id' => $spazio->id,
                // Il nome resta solo nel collegamento al socio
                'titolo' => 'Prenotazione di un socio',
                'dal' => $fascia['dal'],
                'al' => $fascia['al'],
                'socio_id' => $socio->id,
                'stato' => $spazio->soci_approvazione ? PrenotazioneSpazio::STATO_IN_APPROVAZIONE : PrenotazioneSpazio::STATO_CONFERMATA,
                'importo' => $spazio->soci_tariffa,
            ]);
            $spazio->soci_approvazione
                ? $this->avvisa($prenotazione, PrenotazioneSpazio::STATO_IN_APPROVAZIONE)
                : $this->conferma($prenotazione, $spazio, $socio);

            return $prenotazione;
        });
    }

    /** Accetta una richiesta in attesa; false se intanto è cambiata. */
    public function approva(PrenotazioneSpazio $prenotazione): bool
    {
        return DB::transaction(function () use ($prenotazione): bool {
            $spazio = $this->blocca($prenotazione->spazio_id);
            $bloccata = $this->riletta($prenotazione);
            $socio = Socio::query()->withoutGlobalScopes()->find($bloccata?->socio_id);
            if ($bloccata === null || $socio === null || $bloccata->stato !== PrenotazioneSpazio::STATO_IN_APPROVAZIONE) {
                return false;
            }
            $this->conferma($bloccata, $spazio, $socio);

            return true;
        });
    }

    /** Il socio può ancora annullare da solo? */
    public function annullabile(PrenotazioneSpazio $prenotazione): bool
    {
        $adesso = $this->adesso();

        return match ($prenotazione->stato) {
            PrenotazioneSpazio::STATO_IN_APPROVAZIONE => $prenotazione->dal->gt($adesso),
            PrenotazioneSpazio::STATO_CONFERMATA => $prenotazione->dal->gt($adesso)
                && $prenotazione->dal->copy()->subHours($prenotazione->spazio->soci_ore_annullo ?? 0)->gte($adesso),
            default => false,
        };
    }

    /**
     * Annulla e libera l'orario. Una quota non pagata si toglie; con la pagina
     * di pagamento già aperta il link si chiude e la quota si toglie il
     * giorno dopo (pulisci). Una quota pagata resta: il rimborso lo fa la
     * segreteria.
     */
    public function annulla(PrenotazioneSpazio $prenotazione, string $esito): bool
    {
        return DB::transaction(function () use ($prenotazione, $esito): bool {
            $this->blocca($prenotazione->spazio_id);
            $bloccata = $this->riletta($prenotazione);
            if ($bloccata === null || in_array($bloccata->stato, PrenotazioneSpazio::CHIUSI, true)) {
                return false;
            }
            $quota = Quota::query()->withoutGlobalScopes()->whereKey($bloccata->quota_id)->lockForUpdate()->first();
            if ($quota !== null && $quota->payment_token_expires?->isFuture()) {
                $quota->forceFill(['payment_token_expires' => now()])->save();
            }
            $bloccata->forceFill(['stato' => PrenotazioneSpazio::STATO_ANNULLATA, 'paga_entro' => null])->save();
            $this->togliQuota($bloccata, $quota);
            $this->avvisa($bloccata, $esito);

            return true;
        });
    }

    /**
     * Termine per pagare passato: l'orario torna libero. Se è già cominciato
     * la prenotazione resta e la quota è dovuta; con un pagamento online
     * forse in corso si aspetta.
     */
    public function liberaNonPagata(PrenotazioneSpazio $prenotazione): bool
    {
        return DB::transaction(function () use ($prenotazione): bool {
            $this->blocca($prenotazione->spazio_id);
            $bloccata = $this->riletta($prenotazione);
            if ($bloccata === null || $bloccata->stato !== PrenotazioneSpazio::STATO_CONFERMATA || $bloccata->paga_entro === null || $bloccata->paga_entro->isFuture()) {
                return false;
            }
            $quota = Quota::query()->withoutGlobalScopes()->whereKey($bloccata->quota_id)->lockForUpdate()->first();
            if ($quota === null || ! QuoteAttivitaSportive::nonPagata($quota) || $bloccata->dal->lte($this->adesso())) {
                $bloccata->forceFill(['paga_entro' => null])->save();

                return false;
            }

            return ! QuoteAttivitaSportive::pagamentoInCorso($quota) && $this->annulla($bloccata, PrenotazioneSpazioNotification::ESITO_LIBERATA);
        });
    }

    /** Dopo uno spostamento della segreteria: promemoria e quota da pagare seguono il nuovo orario. */
    public function spostata(PrenotazioneSpazio $prenotazione): void
    {
        $prenotazione->forceFill(['promemoria_at' => null])->save();
        $quota = Quota::query()->withoutGlobalScopes()->whereKey($prenotazione->quota_id)->lockForUpdate()->first();
        if ($quota === null || ! QuoteAttivitaSportive::nonPagata($quota)) {
            return;
        }
        $spazio = Spazio::query()->withoutGlobalScopes()->findOrFail($prenotazione->spazio_id);
        $quota->forceFill(['tipo' => $this->descrizione($spazio, $prenotazione), 'data_scadenza' => $prenotazione->dal->toDateString()]
            + ($prenotazione->paga_entro === null ? ['payment_token_expires' => now()->addHours($this->oreFinoA($prenotazione))] : []))->save();
    }

    /** Toglie la quota rimasta a una prenotazione annullata, quando nessun pagamento può più arrivare. */
    public function pulisci(PrenotazioneSpazio $prenotazione): void
    {
        DB::transaction(fn () => $this->togliQuota($prenotazione, Quota::query()->withoutGlobalScopes()->whereKey($prenotazione->quota_id)->lockForUpdate()->first()));
    }

    /** Email al socio, o a chi esercita la tutela se è minorenne, dopo il salvataggio. */
    public function avvisa(PrenotazioneSpazio $prenotazione, string $esito): void
    {
        $socio = Socio::query()->withoutGlobalScopes()->find($prenotazione->socio_id);
        $indirizzo = trim((string) ($socio?->isMinorenne() && filled($socio->tutore_email) ? $socio->tutore_email : $socio?->email));
        if ($socio === null || $indirizzo === '') {
            return;
        }
        $spazio = Spazio::query()->withoutGlobalScopes()->find($prenotazione->spazio_id);
        $notifica = new PrenotazioneSpazioNotification($socio, $spazio->nome ?? '', $prenotazione->quando(), $esito,
            $esito === PrenotazioneSpazio::STATO_CONFERMATA ? $prenotazione->paga_entro?->copy()->timezone('Europe/Rome')->format('d/m/Y H:i') : null);

        DB::afterCommit(function () use ($indirizzo, $notifica): void {
            rescue(fn () => Notification::route('mail', $indirizzo)->notify($notifica));
        });
    }

    private function conferma(PrenotazioneSpazio $prenotazione, Spazio $spazio, Socio $socio): void
    {
        $prenotazione->stato = PrenotazioneSpazio::STATO_CONFERMATA;
        if ((float) $prenotazione->importo > 0) {
            $quota = $this->quote->crea($socio, Quota::CATEGORIA_SPAZIO, (float) $prenotazione->importo, $this->descrizione($spazio, $prenotazione), $prenotazione,
                scadenza: $prenotazione->dal, natura: $spazio->soci_natura, riduzioni: false);
            // Senza termine il link vale fino all'orario prenotato
            $ore = $spazio->soci_ore_pagamento ?? $this->oreFinoA($prenotazione);
            $this->pagamenti->generatePaymentToken($quota, $ore);
            $prenotazione->quota_id = $quota->id;
            $prenotazione->paga_entro = $spazio->soci_ore_pagamento === null ? null : now()->addHours($ore);
        }
        $prenotazione->save();
        $this->avvisa($prenotazione, PrenotazioneSpazio::STATO_CONFERMATA);
    }

    private function descrizione(Spazio $spazio, PrenotazioneSpazio $prenotazione): string
    {
        return mb_substr("{$spazio->nome} {$prenotazione->quando()}", 0, 100);
    }

    private function oreFinoA(PrenotazioneSpazio $prenotazione): int
    {
        return max(24, (int) ceil(OraItaliana::adesso()->diffInHours($prenotazione->dal)));
    }

    private function togliQuota(PrenotazioneSpazio $prenotazione, ?Quota $quota): void
    {
        if ($quota !== null && QuoteAttivitaSportive::eliminabile($quota)) {
            $prenotazione->forceFill(['quota_id' => null])->save();
            $quota->delete();
        }
    }

    /** @return Builder<PrenotazioneSpazio> */
    private function occupate(Spazio $spazio): Builder
    {
        return PrenotazioneSpazio::query()->withoutGlobalScopes()->occupanti()->where('spazio_id', $spazio->id);
    }

    private function blocca(string $spazioId): Spazio
    {
        return Spazio::query()->withoutGlobalScopes()->whereKey($spazioId)->lockForUpdate()->firstOrFail();
    }

    private function riletta(PrenotazioneSpazio $prenotazione): ?PrenotazioneSpazio
    {
        return PrenotazioneSpazio::query()->withoutGlobalScopes()->whereKey($prenotazione->id)->lockForUpdate()->first();
    }

    /** @throws ValidationException */
    private function rifiuta(string $messaggio): never
    {
        throw ValidationException::withMessages(['inizio' => $messaggio]);
    }
}

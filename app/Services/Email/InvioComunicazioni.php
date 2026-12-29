<?php

namespace App\Services\Email;

use App\Models\Associazione;
use App\Models\ComunicazioneProgrammata;
use App\Services\Comunicazione\NewsletterService;
use App\Services\RegistroAttivita\Annota;
use App\Support\PerimetroSedi;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Facades\Activity;

/**
 * Invio di comunicazioni e newsletter a un gruppo di soci, subito o da una
 * data scelta. «Invia ora» e il comando comunicazioni:invia-programmate
 * passano di qui: i destinatari si calcolano sempre quando si accoda.
 */
class InvioComunicazioni
{
    /** Oltre questo ritardo (cron fermo) un messaggio può non avere più senso: decide una persona. */
    public const ORE_RITARDO_MASSIMO = 24;

    public function __construct(
        private readonly EmailService $emailService,
        private readonly RecipientSelector $recipients,
        private readonly EmailLayout $layout,
        private readonly NewsletterService $newsletter,
    ) {}

    /**
     * Accoda una comunicazione, un'email per socio con i segnaposto risolti.
     *
     * @param  string  $corpo  HTML già ripulito
     * @param  list<string>|null  $sedi
     * @return int quante email sono in coda
     */
    public function accoda(Associazione $associazione, string $oggetto, string $corpo, string $tipo, ?string $filtro, ?array $sedi = null, ?string $batch = null): int
    {
        $destinatari = $this->recipients->destinatari($associazione->id, $tipo, $filtro, $sedi);
        $servizio = RecipientSelector::diServizio($tipo);
        $batch ??= (string) Str::uuid();
        // L'app lavora in UTC: dopo mezzanotte la data italiana è già quella del giorno dopo
        $adesso = now(ComunicazioneProgrammata::FUSO);
        $date = ['ANNO' => $adesso->format('Y'), 'DATA_CORRENTE' => $adesso->format('d/m/Y')];

        return DB::transaction(function () use ($destinatari, $servizio, $associazione, $oggetto, $corpo, $batch, $date): int {
            $scritte = [];
            foreach ($destinatari as $persona) {
                $socio = $persona['socio'];
                $valori = EmailPlaceholders::buildValues($associazione, $socio, $date + ($socio !== null ? [] : [
                    'NOME' => $persona['nome'], 'COGNOME' => $persona['cognome'], 'EMAIL' => $persona['email'], 'NUMERO_SOCIO' => '', 'DATA_ISCRIZIONE' => '', 'LINK_DISISCRIZIONE' => '',
                ]));
                // Da un avviso di servizio non ci si disiscrive
                $email = $this->layout->wrap(EmailPlaceholders::render($corpo, $valori), $associazione, $servizio ? null : $socio);
                EmailTroppoLunga::controlla($email);
                $titolo = EmailPlaceholders::render($oggetto, $valori);
                // Due fratelli nello stesso corso: al genitore una volta sola, se il testo non cambia
                $impronta = hash('sha256', mb_strtolower($persona['email'])."\n".$titolo."\n".$email);
                if ($servizio && isset($scritte[$impronta])) {
                    continue;
                }
                $scritte[$impronta] = true;

                $this->emailService->queueEmail(
                    $associazione->id,
                    $persona['email'],
                    trim($persona['nome'].' '.$persona['cognome']),
                    $titolo,
                    $email,
                    $socio?->id,
                    $batch,
                    'comunicazione' // fisso, anche per comunicazioni libere (come il legacy)
                );
            }

            return count($scritte);
        });
    }

    /**
     * @param  array<string, mixed>  $dati  attributi di ComunicazioneProgrammata, con invia_dal in ora italiana
     */
    public function programma(string $associazioneId, array $dati, ?string $autore): ComunicazioneProgrammata
    {
        $nuova = new ComunicazioneProgrammata([...$this->attributi($dati), 'associazione_id' => $associazioneId, 'creata_da' => $autore, 'sedi_ids' => PerimetroSedi::sedi()]);
        $this->controllaDestinazione($nuova);

        return DB::transaction(function () use ($nuova): ComunicazioneProgrammata {
            // Il lock mette in fila due clic ravvicinati: il secondo trova già l'invio uguale
            Associazione::query()->whereKey($nuova->associazione_id)->lockForUpdate()->first();
            $uguale = ComunicazioneProgrammata::forAssociazione($nuova->associazione_id)
                ->where('stato', ComunicazioneProgrammata::STATO_PROGRAMMATA)
                ->where('invia_dal', $nuova->invia_dal)
                ->get()
                ->contains(fn (ComunicazioneProgrammata $c): bool => $c->only(['tipo', 'oggetto', 'corpo_html', 'annunci_ids', 'recipient_type', 'recipient_filter_id'])
                    === $nuova->only(['tipo', 'oggetto', 'corpo_html', 'annunci_ids', 'recipient_type', 'recipient_filter_id']));
            if ($uguale) {
                throw ValidationException::withMessages(['invia_dal' => 'Un invio uguale è già programmato per quest\'ora.']);
            }
            $nuova->save();

            return $nuova;
        });
    }

    /**
     * Cambia un invio non ancora partito; se era rimasto fermo per un problema torna programmato.
     *
     * @param  array<string, mixed>  $dati
     */
    public function modifica(ComunicazioneProgrammata $programmata, array $dati): bool
    {
        $nuovi = $this->attributi($dati);
        $this->controllaDestinazione((clone $programmata)->fill($nuovi));

        return $this->seAperta($programmata, fn (ComunicazioneProgrammata $riga): array => [
            ...$nuovi,
            'sedi_ids' => $this->sediConsentite($riga),
            'stato' => ComunicazioneProgrammata::STATO_PROGRAMMATA,
            'motivo' => null,
        ]);
    }

    public function annulla(ComunicazioneProgrammata $programmata): bool
    {
        return $this->seAperta($programmata, fn (): array => ['stato' => ComunicazioneProgrammata::STATO_ANNULLATA]);
    }

    /**
     * Passa l'invio in coda. L'UPDATE condizionato e le email stanno nella
     * stessa transazione: due esecuzioni insieme non accodano due volte e un
     * errore a metà rimette tutto com'era.
     *
     * @param  bool  $subito  chiesto da una persona, senza aspettare l'ora
     * @return ComunicazioneProgrammata|null null se non c'era più niente da inviare
     */
    public function invia(ComunicazioneProgrammata $programmata, bool $subito = false): ?ComunicazioneProgrammata
    {
        return DB::transaction(function () use ($programmata, $subito): ?ComunicazioneProgrammata {
            $batch = (string) Str::uuid();
            $presa = ComunicazioneProgrammata::forAssociazione($programmata->associazione_id)
                ->whereKey($programmata->id)
                ->when(
                    $subito,
                    fn ($q) => $q->whereIn('stato', ComunicazioneProgrammata::APERTI),
                    fn ($q) => $q->where('stato', ComunicazioneProgrammata::STATO_PROGRAMMATA)->where('invia_dal', '<=', now()),
                )
                ->update(['stato' => ComunicazioneProgrammata::STATO_ACCODATA, 'batch_id' => $batch, 'accodata_il' => now(), 'motivo' => null]);
            if ($presa === 0) {
                return null;
            }

            // Riletta ora: testo e destinatari possono essere cambiati da quando il comando l'ha trovata
            $riga = ComunicazioneProgrammata::forAssociazione($programmata->associazione_id)->findOrFail($programmata->id);
            $riga->sedi_ids = $this->sediConsentite($riga);
            $esito = ! $subito && $riga->invia_dal->lt(now()->subHours(self::ORE_RITARDO_MASSIMO))
                ? 'L\'ora è passata da più di un giorno senza che il gestionale potesse inviare. Controlla il testo e invia di nuovo.'
                : Activity::defaultCauser(auth()->user() ?? $riga->autore, fn (): int|string => $this->accodaRiga($riga, $batch));

            $riga->update(is_int($esito)
                ? ['destinatari' => $esito]
                : ['stato' => ComunicazioneProgrammata::STATO_NON_INVIATA, 'motivo' => $esito, 'batch_id' => null, 'accodata_il' => null]);
            if (is_int($esito) && ! $riga->isNewsletter()) {
                // Della newsletter resta la sua riga; nel registro l'invio è di chi l'ha programmato
                Annota::invio($riga, $riga->oggetto, $esito, $riga->autore);
            }

            return $riga;
        });
    }

    /** @return int|string quante email, o perché non è partita */
    private function accodaRiga(ComunicazioneProgrammata $riga, string $batch): int|string
    {
        $associazione = Associazione::query()->findOrFail($riga->associazione_id);
        if (! $this->emailService->isConfigured($associazione)) {
            return 'La posta (SMTP) non è configurata.';
        }
        if ($riga->destinazione() === null) {
            return RecipientSelector::diServizio($riga->recipient_type)
                ? 'Il corso, l\'evento, la squadra o il turno scelto non esiste più.'
                : 'La categoria, la sede, il tag, il gruppo o l\'elenco scelto non esiste più.';
        }

        try {
            $quante = $this->accodaDestinatari($associazione, $riga, $batch);
        } catch (EmailTroppoLunga $e) {
            // Le email già create per altri soci sono state annullate con la loro transazione
            return $e->getMessage();
        }

        return match (true) {
            $quante !== 0 => $quante,
            RecipientSelector::diServizio($riga->recipient_type) => 'Nessun iscritto da raggiungere: serve un\'email che funziona.',
            default => 'Nessun socio attivo da raggiungere: servono un\'email che funziona e il consenso alle comunicazioni.',
        };
    }

    /** @return int|string quante email, o perché non è partita */
    private function accodaDestinatari(Associazione $associazione, ComunicazioneProgrammata $riga, string $batch): int|string
    {
        if ($riga->isNewsletter()) {
            $annunci = $this->newsletter->annunciPubblicati($associazione->id, $riga->annunci_ids ?? []);
            if ($annunci->isEmpty()) {
                return 'Nessuno degli annunci scelti è ancora pubblicato.';
            }

            return $this->recipients->count($associazione->id, 'all', null, $riga->sedi_ids) === 0 ? 0
                : $this->newsletter->invia($associazione, $annunci, $riga->oggetto, $riga->autore, $riga->sedi_ids, $batch)->inviata_a;
        }

        return $this->accoda($associazione, $riga->oggetto, (string) $riga->corpo_html, $riga->recipient_type, $riga->recipient_filter_id, $riga->sedi_ids, $batch);
    }

    /**
     * Chi vede solo alcune sedi non raggiunge le altre, anche se il limite gli
     * è stato dato dopo: vale per chi agisce e per l'autore, che all'ora
     * prevista non è collegato. Il limite già scritto si può solo stringere.
     *
     * @return list<string>|null
     */
    private function sediConsentite(ComunicazioneProgrammata $riga): ?array
    {
        $sedi = $riga->sedi_ids;
        foreach ([PerimetroSedi::sedi(), $riga->autore ? PerimetroSedi::sediDi($riga->autore) : null] as $limite) {
            if ($limite !== null) {
                $sedi = $sedi === null ? $limite : array_values(array_intersect($sedi, $limite));
            }
        }

        return $sedi;
    }

    /**
     * @param  array<string, mixed>  $dati
     * @return array<string, mixed>
     */
    private function attributi(array $dati): array
    {
        if (blank($dati['invia_dal'] ?? null)) {
            throw ValidationException::withMessages(['invia_dal' => 'Scegli la data e l\'ora.']);
        }

        return [...$dati, 'invia_dal' => ComunicazioneProgrammata::daOraItaliana($dati['invia_dal'])];
    }

    private function controllaDestinazione(ComunicazioneProgrammata $programmata): void
    {
        if ($programmata->destinazione() === null) {
            throw ValidationException::withMessages(['recipient_filter_id' => 'Seleziona il filtro destinatari.']);
        }
    }

    /** @param  Closure(ComunicazioneProgrammata): array<string, mixed>  $valori  calcolati sulla riga di adesso */
    private function seAperta(ComunicazioneProgrammata $programmata, Closure $valori): bool
    {
        return DB::transaction(function () use ($programmata, $valori): bool {
            $riga = ComunicazioneProgrammata::forAssociazione($programmata->associazione_id)
                ->whereKey($programmata->id)
                ->whereIn('stato', ComunicazioneProgrammata::APERTI)
                ->lockForUpdate()
                ->first();

            return $riga !== null && $riga->update($valori($riga));
        });
    }
}

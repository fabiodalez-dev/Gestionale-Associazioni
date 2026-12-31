<?php

namespace App\Services\Prenotazioni;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\EventiVita\PresenzeSociService;
use App\Services\Tessere\IdentificaSocio;
use App\Services\Tessere\SocioNonAmmessoException;
use App\Support\EsitoLettura;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Check-in di un biglietto (prenotazione), estratto da
 * CheckinBigliettoController per l'importazione da file (issue #66).
 *
 * - confermata con posti da far entrare → registra tutti i posti rimanenti
 *   (posti_entrati = posti), checkin_at al primo ingresso, origine
 *   "biglietto" e checkin_utente_id;
 * - già usato per tutti i posti → "già registrato" con l'orario;
 * - stati non validi, evento diverso o annullato → non valido con il motivo;
 * - biglietto inesistente (anche di un'altra associazione) → non trovato.
 *
 * Il corpo dell'esito è la risposta JSON dello scanner.
 *
 * Modalità ASD/SSD (issue #83): il socio collegato all'account del
 * biglietto passa dal controllo del certificato medico, con la modalità
 * (nessuno, avviso, blocco) e l'ambito (ovunque, solo lezioni)
 * dell'associazione. In blocco, senza certificato valido entra il resto
 * del biglietto ma non il socio: il suo posto resta da far entrare e una
 * nuova scansione lo ammette quando il certificato è in regola; un
 * biglietto del solo socio è rifiutato. Il motivo (dato sanitario) e gli
 * avvisi vanno solo a chi può vedere il socio.
 */
class CheckinBigliettoService
{
    /** Biglietto valido, ma per un evento diverso da quello scelto. */
    public const ALTRO_EVENTO = 'evento_mismatch';

    public function __construct(
        private readonly PresenzeSociService $presenze,
        private readonly IdentificaSocio $identifica,
    ) {}

    /**
     * @param  array{qr_token?: ?string, codice?: ?string}  $identificativo
     * @param  Utente|null  $operatore  chi registra: senza il permesso di vedere il socio riceve un rifiuto generico e nessun avviso
     */
    public function registra(array $identificativo, ?string $eventoId, ?string $utenteId, ?Utente $operatore = null): EsitoLettura
    {
        return $this->conBiglietto(Prenotazione::query(), $identificativo, $eventoId, $utenteId, fn (Socio $socio): bool => $operatore !== null && $operatore->can('view', $socio), $operatore === null);
    }

    /**
     * Dall'API, dove non c'è una sessione a fissare l'associazione: vale quella
     * dell'evento, e chi legge i soci lo dice la credenziale (per un token,
     * dentro le sedi di chi lo possiede). Di un biglietto per un altro evento
     * non dice di chi è.
     *
     * @param  array{qr_token?: ?string, codice?: ?string}  $identificativo
     * @param  CarbonInterface|null  $quando  ora della lettura, se fatta senza rete e inviata dopo
     */
    public function registraPerEvento(Evento $evento, array $identificativo, ?string $utenteId, bool $vedeSoci, ?CarbonInterface $quando = null): EsitoLettura
    {
        $esito = $this->conBiglietto(Prenotazione::query()->forAssociazione($evento->associazione_id), $identificativo, $evento->id, $utenteId, fn (Socio $socio): bool => $vedeSoci && Socio::query()->forAssociazione($socio->associazione_id)->whereKey($socio->id)->exists(), quando: $quando);

        return ($esito->corpo['code'] ?? null) === self::ALTRO_EVENTO
            ? new EsitoLettura($esito->esito, 'Il biglietto appartiene a un altro evento.', ['success' => false, 'error' => 'Il biglietto appartiene a un altro evento.', 'code' => self::ALTRO_EVENTO], $esito->stato)
            : $esito;
    }

    /**
     * @param  Builder<Prenotazione>  $query
     * @param  array{qr_token?: ?string, codice?: ?string}  $identificativo
     * @param  Closure(Socio): bool  $vede  chi registra può vedere il socio?
     * @param  bool  $senzaOperatore  registrazione senza una persona: il motivo del rifiuto resta scritto
     */
    private function conBiglietto(Builder $query, array $identificativo, ?string $eventoId, ?string $utenteId, Closure $vede, bool $senzaOperatore = false, ?CarbonInterface $quando = null): EsitoLettura
    {
        $query->with([
            'evento' => fn ($q) => $q->withoutGlobalScope('associazione'),
            'account' => fn ($q) => $q->withoutGlobalScope('associazione'),
        ]);

        if (! empty($identificativo['qr_token'])) {
            $query->where('qr_token', strtolower((string) $identificativo['qr_token']));
        } else {
            $query->where('codice', strtoupper(trim((string) ($identificativo['codice'] ?? ''))));
        }

        /** @var Prenotazione|null $prenotazione */
        $prenotazione = $query->first();

        if ($prenotazione === null) {
            return new EsitoLettura(EsitoLettura::NON_TROVATO, 'Biglietto non trovato.', [
                'success' => false,
                'error' => 'Biglietto non trovato.',
                'code' => 'biglietto_not_found',
            ], 404);
        }

        // Scanner con evento selezionato: il biglietto deve essere di quell'evento
        if (! empty($eventoId) && $prenotazione->evento_id !== $eventoId) {
            return $this->nonValido(
                $prenotazione,
                'Il biglietto appartiene a un altro evento'
                    .($prenotazione->evento !== null ? ': '.$prenotazione->evento->titolo : '').'.',
                self::ALTRO_EVENTO,
            );
        }

        // Evento eliminato (nel cestino) o annullato: nessun ingresso
        if ($prenotazione->evento === null || $prenotazione->evento->isAnnullato()) {
            return $this->nonValido($prenotazione, 'Evento annullato: il biglietto non è più valido.', 'evento_annullato');
        }

        if ($prenotazione->stato !== Prenotazione::STATO_CONFERMATA) {
            return $this->statoNonValido($prenotazione);
        }

        if ($prenotazione->isEntrataCompleta()) {
            return $this->giaUtilizzato($prenotazione);
        }

        $giorno = IdentificaSocio::giornoLettura($prenotazione->evento, $quando);
        // Certificato medico del socio titolare (modalità ASD): in blocco
        // il suo posto resta fuori, gli altri entrano
        [$socio, $rifiutoSocio] = $this->controlloCertificato($prenotazione, fn (Socio $socio): bool => $senzaOperatore || $vede($socio), $giorno);
        $postiAmmessi = (int) $prenotazione->posti - ($rifiutoSocio !== null ? 1 : 0);

        if ($rifiutoSocio !== null && $postiAmmessi - (int) $prenotazione->posti_entrati <= 0) {
            return new EsitoLettura(EsitoLettura::NON_VALIDO, $rifiutoSocio['error'], [
                'success' => false,
                'error' => $rifiutoSocio['error'],
                'code' => $rifiutoSocio['code'],
                'biglietto' => $this->biglietto($prenotazione),
            ], $rifiutoSocio['status']);
        }

        $adesso = $quando ?? now();

        // Check-in e registrazione del socio collegato all'account tra i
        // partecipanti confermati nella stessa transazione: se la seconda
        // fallisce il biglietto non risulta usato e la scansione si ripete.
        // La riga è riletta con lock (stesso ordine del check-in con la
        // tessera: prenotazione, poi partecipante): con due scansioni
        // simultanee dello stesso QR una sola registra l'ingresso, e i posti
        // da far entrare sono quelli rimasti dopo un eventuale check-in
        // concorrente con la tessera del socio
        $postiRegistrati = DB::transaction(function () use ($prenotazione, $adesso, $utenteId, $postiAmmessi, $rifiutoSocio): int {
            /** @var Prenotazione|null $bloccata */
            $bloccata = Prenotazione::query()
                ->withoutGlobalScope('associazione')
                ->whereKey($prenotazione->id)
                ->lockForUpdate()
                ->first();

            if ($bloccata === null || $bloccata->stato !== Prenotazione::STATO_CONFERMATA) {
                return 0;
            }

            // Biglietto già passato senza il socio titolare (escluso per il
            // certificato), che poi è entrato con la tessera: il posto rimasto
            // è il suo e risulta usato, non fa entrare un'altra persona
            if ($bloccata->checkin_at !== null
                && $bloccata->checkin_origine === Prenotazione::CHECKIN_ORIGINE_BIGLIETTO
                && $bloccata->postiDaEntrare() > 0
                && $this->titolarePresente($prenotazione)) {
                $bloccata->forceFill(['posti_entrati' => (int) $bloccata->posti_entrati + 1])->save();
            }

            // Senza il posto del socio escluso dal controllo del certificato
            $daEntrare = max(0, min($bloccata->postiDaEntrare(), $postiAmmessi - (int) $bloccata->posti_entrati));

            if ($daEntrare === 0) {
                return 0;
            }

            // La scansione fa entrare tutti i posti rimanenti; su un ingresso
            // già iniziato (socio entrato con la tessera) checkin_at resta il
            // primo ingresso. L'origine diventa "biglietto": il check-in non
            // si annulla più con la partecipazione del socio
            $bloccata->forceFill([
                'checkin_at' => $bloccata->checkin_at ?? $adesso,
                'posti_entrati' => (int) $bloccata->posti_entrati + $daEntrare,
                'checkin_origine' => Prenotazione::CHECKIN_ORIGINE_BIGLIETTO,
                'checkin_utente_id' => $utenteId,
            ])->save();

            // Il socio escluso non risulta presente
            if ($rifiutoSocio === null) {
                $this->presenze->registraSociDellePrenotazioni($prenotazione->evento, [$prenotazione->id], $adesso);
            }

            return $daEntrare;
        });

        // Dati aggiornati (anche dopo una corsa persa)
        $prenotazione->refresh();

        if ($postiRegistrati === 0) {
            return $prenotazione->stato !== Prenotazione::STATO_CONFERMATA
                ? $this->statoNonValido($prenotazione)
                : $this->giaUtilizzato($prenotazione);
        }

        $posti = (int) $prenotazione->posti;
        $giaEntrati = $posti - $postiRegistrati;
        $messaggio = $giaEntrati > 0
            ? 'Check-in registrato: '.$this->posti($postiRegistrati).' da far entrare, '.$this->posti($giaEntrati).' già '.($giaEntrati === 1 ? 'entrato' : 'entrati').'.'
            : 'Check-in registrato.';

        $avvisi = [];
        if ($rifiutoSocio !== null && $rifiutoSocio['nascosto']) {
            // Chi non vede il socio non deve capire che il titolare è escluso
            // (sul biglietto il motivo può essere solo il certificato medico)
            $messaggio = 'Check-in registrato: '.$this->posti($postiRegistrati).' da far entrare, 1 posto da verificare in segreteria.';
        } elseif ($rifiutoSocio !== null) {
            $messaggio = 'Check-in registrato: '.$this->posti($postiRegistrati).' da far entrare. Il socio titolare del biglietto non entra: '
                .lcfirst($rifiutoSocio['error']);
        } elseif ($socio !== null && $vede($socio)) {
            // Avvisi sul certificato (modalità avviso, o in scadenza): dato
            // sanitario, solo a chi può vedere il socio
            $avvisi = $this->identifica->avvisi($socio, giorno: $giorno);
        }

        return new EsitoLettura(EsitoLettura::REGISTRATO, $messaggio, [
            'success' => true,
            'already_checked_in' => false,
            'message' => $messaggio,
            'checkin_at' => $prenotazione->checkin_at?->toIso8601String(),
            'posti_registrati' => $postiRegistrati,
            'biglietto' => $this->biglietto($prenotazione),
        ] + ($rifiutoSocio !== null ? ['posti_da_verificare' => 1] : [])
          + ($rifiutoSocio !== null && ! $rifiutoSocio['nascosto'] ? ['socio_escluso' => true] : [])
          + ($avvisi !== [] ? ['avvisi' => $avvisi] : []));
    }

    /**
     * Socio collegato all'account del biglietto da controllare per il
     * certificato medico (modalità ASD attiva, controllo acceso e valido
     * per questo evento secondo l'ambito) e, se il controllo in blocco lo
     * esclude, il rifiuto per l'operatore. [null, null] se non c'è nulla da
     * controllare: nessun socio attivo collegato, modalità spenta o socio
     * già entrato (es. con la tessera).
     *
     * Per chi non può vedere il socio il rifiuto è neutro ('nascosto'):
     * non nomina il titolare né il certificato.
     *
     * @param  Closure(Socio): bool  $mostraMotivo
     * @return array{0: Socio|null, 1: array{error: string, code: string, status: int, nascosto: bool}|null}
     */
    private function controlloCertificato(Prenotazione $prenotazione, Closure $mostraMotivo, ?CarbonInterface $giorno): array
    {
        $socioId = $prenotazione->socio_tutelato_id ?? $prenotazione->account?->socio_id;
        $evento = $prenotazione->evento;
        if ($socioId === null || $evento === null) {
            return [null, null];
        }

        $asd = Associazione::query()->find($prenotazione->associazione_id)?->asd();
        if ($asd === null || ! $asd->attiva || ! $asd->certificatoPerCheckin($evento->isLezione())) {
            return [null, null];
        }

        $socio = Socio::query()->withoutGlobalScopes()
            ->whereKey($socioId)
            ->where('associazione_id', $prenotazione->associazione_id)
            ->whereNull('deleted_at')
            ->where('stato', Socio::STATO_ATTIVO)
            ->first();

        // Già presente (entrato con la tessera): il suo posto non si controlla di nuovo
        if ($socio === null || $this->titolarePresente($prenotazione)) {
            return [null, null];
        }

        try {
            $this->identifica->controllaCertificato($socio, $giorno);
        } catch (SocioNonAmmessoException $e) {
            if (! $mostraMotivo($socio)) {
                return [$socio, [
                    'error' => 'Posto da verificare in segreteria: il biglietto non fa entrare altre persone.',
                    'code' => SocioNonAmmessoException::NON_CONSENTITO,
                    'status' => 400,
                    'nascosto' => true,
                ]];
            }

            return [$socio, ['error' => $e->getMessage(), 'code' => $e->codice, 'status' => $e->status, 'nascosto' => false]];
        }

        return [$socio, null];
    }

    /** Il socio dell'account del biglietto è già tra i partecipanti confermati. */
    private function titolarePresente(Prenotazione $prenotazione): bool
    {
        $socioId = $prenotazione->socio_tutelato_id ?? $prenotazione->account?->socio_id;

        return $socioId !== null && EventoPartecipante::query()->withoutGlobalScopes()
            ->where('evento_id', $prenotazione->evento_id)
            ->where('socio_id', $socioId)
            ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)
            ->exists();
    }

    /**
     * Tutti i posti del biglietto risultano già entrati: warning con
     * l'orario del primo ingresso, non errore.
     */
    private function giaUtilizzato(Prenotazione $prenotazione): EsitoLettura
    {
        $checkin = $prenotazione->checkin_at;
        $messaggio = 'Biglietto già utilizzato alle '.$checkin?->format('H:i').' del '.$checkin?->format('d/m/Y').'.';

        return new EsitoLettura(EsitoLettura::GIA_REGISTRATO, $messaggio, [
            'success' => true,
            'already_checked_in' => true,
            'message' => $messaggio,
            'checkin_at' => $checkin?->toIso8601String(),
            'posti_registrati' => 0,
            'biglietto' => $this->biglietto($prenotazione),
        ]);
    }

    private function statoNonValido(Prenotazione $prenotazione): EsitoLettura
    {
        $messaggio = $this->motivoStato($prenotazione->stato);

        return new EsitoLettura(EsitoLettura::NON_VALIDO, $messaggio, [
            'success' => false,
            'error' => $messaggio,
            'code' => 'stato_non_valido',
            'stato' => $prenotazione->stato,
            'biglietto' => $this->biglietto($prenotazione),
        ], 409);
    }

    private function nonValido(Prenotazione $prenotazione, string $messaggio, string $codice): EsitoLettura
    {
        return new EsitoLettura(EsitoLettura::NON_VALIDO, $messaggio, [
            'success' => false,
            'error' => $messaggio,
            'code' => $codice,
            'biglietto' => $this->biglietto($prenotazione),
        ], 409);
    }

    /**
     * Etichetta "1 posto" / "N posti" per i messaggi dello scanner.
     */
    private function posti(int $posti): string
    {
        return $posti === 1 ? '1 posto' : $posti.' posti';
    }

    private function motivoStato(string $stato): string
    {
        return match ($stato) {
            Prenotazione::STATO_IN_ATTESA_PAGAMENTO => 'Pagamento non ancora completato: il biglietto non è valido.',
            Prenotazione::STATO_ACCONTO_PAGATO => 'Manca il saldo: il biglietto vale solo dopo averlo pagato.',
            Prenotazione::STATO_LISTA_ATTESA => 'Prenotazione in lista d\'attesa: non è un biglietto valido.',
            Prenotazione::STATO_ANNULLATA => 'Prenotazione annullata.',
            Prenotazione::STATO_SCADUTA => 'Prenotazione scaduta: pagamento non effettuato nei termini.',
            default => 'Biglietto non valido.',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function biglietto(Prenotazione $prenotazione): array
    {
        return [
            'codice' => $prenotazione->codice,
            'posti' => (int) $prenotazione->posti,
            'posti_entrati' => (int) $prenotazione->posti_entrati,
            'posti_da_entrare' => $prenotazione->postiDaEntrare(),
            'stato' => $prenotazione->stato,
            'evento_titolo' => $prenotazione->evento?->titolo,
            'account_nome' => $prenotazione->titolare()?->nome,
            'account_cognome' => $prenotazione->titolare()?->cognome,
        ];
    }
}

<?php

namespace App\Services\ApiV1;

use App\Jobs\ConsegnaWebhook;
use App\Models\Annuncio;
use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Models\Cessazione;
use App\Models\Donazione;
use App\Models\Evento;
use App\Models\MessaggioSegreteria;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RegistrazioneProtocollo;
use App\Models\RegistroArchiviato;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaSegreteria;
use App\Models\RispostaModulo;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Verbale;
use App\Models\VerbaleFirmatario;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Rules\HostSmtpPubblico;
use App\Support\ContestoDiSistema;
use App\Support\HostInterni;
use App\Support\Media\CaricaAllegato;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Traduce le modifiche ai dati negli eventi dei webhook e accoda le consegne.
 */
class WebhookInUscita
{
    /** Campi che cambiano con accessi e invii automatici, non con una modifica del socio */
    private const CAMPI_TECNICI = ['updated_at', 'password_hash', 'password_reset_token', 'password_reset_expires', 'rinnovo_token', 'rinnovo_token_expires', 'email_opt_out_token', 'remember_token'];

    private const CAMPI_RICHIESTA = ['socio_id', 'argomento', 'stato', 'da_rispondere'];

    /** Ciò che un sito esterno mostra di un evento: se cambia, va aggiornato */
    private const CAMPI_EVENTO = ['titolo', 'descrizione', 'data_evento', 'data_fine', 'luogo', 'latitudine', 'longitudine', 'prezzo', 'capienza', 'lista_attesa_attiva', 'stato_pubblicazione', 'solo_soci',
        'iscrizioni_aperte', 'iscrizioni_dal', 'iscrizioni_al', 'annullato_at', 'rinviato_at', 'rinviato_dal', 'avviso_cambio', 'scheda_uscita', 'immagine_url'];

    private const CAMPI_ANNUNCIO = ['titolo', 'tipo', 'corpo_html', 'data_assemblea', 'luogo_assemblea', 'ordine_del_giorno', 'evento_id', 'pubblicato_dal', 'pubblicato_al', 'in_evidenza', 'solo_soci'];

    /** La coda è la stessa delle email. */
    public const MASSIMO_RIPROVE = 100;

    public static function dimentica(string $associazioneId): void
    {
        Cache::forget('webhook-uscita:'.$associazioneId);
    }

    public function modificato(Model $modello, bool $creato): void
    {
        if ($modello instanceof Annuncio) {
            $this->annuncio($modello);

            return;
        }
        if ($modello instanceof VerbaleFirmatario) {
            if ($modello->firmato_at !== null && $modello->wasChanged('firmato_at')) {
                $this->verbaleFirmato($modello);
            }

            return;
        }
        $this->manda($modello, $this->eventi($modello, $creato));
    }

    /**
     * Allegato aggiunto o tolto a un verbale già approvato: chi lo ha archiviato
     * ha una copia che non è più quella. Prima dell'approvazione non lo sa nessuno.
     */
    public function allegatiCambiati(Model $modello): void
    {
        if ($modello instanceof Verbale && $modello->approvato) {
            // Lo vede anche chi rilegge l'elenco senza ricevere gli avvisi
            $modello->touchQuietly();
            $this->manda($modello, ['verbale.allegati_cambiati']);
        }
    }

    /** L'ultima firma, oppure tolto l'unico che non aveva firmato: l'avviso parla del verbale, non della persona. */
    private function verbaleFirmato(VerbaleFirmatario $firmatario): void
    {
        $verbale = Verbale::allTenants()->find($firmatario->verbale_id);
        if ($verbale?->firmatoDaTutti() === true) {
            $this->manda($verbale, ['verbale.firmato']);
        }
    }

    /**
     * L'annuncio è visibile: lo si dice una volta sola, anche se il salvataggio
     * e il controllo degli annunci programmati arrivano insieme.
     */
    public function annuncioVisibile(Annuncio $annuncio): bool
    {
        $primo = Annuncio::allTenants()->whereKey($annuncio->id)->whereNull('webhook_inviato_at')->toBase()->update(['webhook_inviato_at' => now()]) === 1;
        if ($primo) {
            $annuncio->forceFill(['webhook_inviato_at' => now()])->syncOriginalAttribute('webhook_inviato_at');
            $this->manda($annuncio, ['annuncio.pubblicato']);
        }

        return $primo;
    }

    /** Con le date che aveva prima di questo salvataggio, adesso non si vedrebbe. */
    private function ricomparso(Annuncio $annuncio): bool
    {
        $prima = array_intersect_key($annuncio->getPrevious(), ['pubblicato_dal' => true, 'pubblicato_al' => true]);

        return $prima !== [] && ! (clone $annuncio)->forceFill($prima)->isPubblicato();
    }

    private function annuncio(Annuncio $annuncio): void
    {
        if ($annuncio->isPubblicato() && $this->ricomparso($annuncio)) {
            // Scaduto o ritirato e poi rimesso: è di nuovo una pubblicazione
            Annuncio::allTenants()->whereKey($annuncio->id)->toBase()->update(['webhook_inviato_at' => null]);
        }
        if ($annuncio->isPubblicato() && $this->annuncioVisibile($annuncio)) {
            return;
        }
        $noto = Annuncio::allTenants()->whereKey($annuncio->id)->whereNotNull('webhook_inviato_at');
        if (! $annuncio->wasChanged(self::CAMPI_ANNUNCIO) || ! $noto->exists()) {
            return;
        }
        $this->manda($annuncio, ['annuncio.aggiornato']);
        if ($annuncio->pubblicato_dal === null || $annuncio->pubblicato_dal->gt(Annuncio::adesso())) {
            // Tornato in bozza o rimandato: quando ricompare è di nuovo una pubblicazione
            $noto->toBase()->update(['webhook_inviato_at' => null]);
            $annuncio->forceFill(['webhook_inviato_at' => null])->syncOriginalAttribute('webhook_inviato_at');
        }
    }

    /** Eliminato: chi lo aveva pubblicato altrove deve toglierlo. */
    public function eliminato(Model $modello): void
    {
        if ($modello instanceof Annuncio && $modello->getRawOriginal('webhook_inviato_at') !== null) {
            $this->manda($modello, ['annuncio.eliminato']);
        }
        if ($modello instanceof VerbaleFirmatario) {
            $this->verbaleFirmato($modello);
        }
        // Svuotare il cestino toglie una cosa già annunciata come eliminata
        $dalCestino = $modello instanceof Evento && $modello->isForceDeleting() && $modello->getRawOriginal('deleted_at') !== null;
        if ($modello instanceof Evento && ! $dalCestino && $modello->stato_pubblicazione === Evento::STATO_PUBBLICATO) {
            $this->manda($modello, ['evento.eliminato']);
        }
    }

    /** @param  list<string>  $eventi */
    private function manda(Model $modello, array $eventi): void
    {
        // Un file non ha un'associazione sua: conta quella di ciò a cui è allegato
        $associazioneId = (string) ($modello instanceof Media ? $modello->model : $modello)?->getAttribute('associazione_id');
        if ($eventi === [] || $associazioneId === '') {
            return;
        }

        // In cache perché un'importazione salva migliaia di soci
        /** @var array<string, list<string>> $webhook */
        $webhook = Cache::rememberForever('webhook-uscita:'.$associazioneId, fn () => WebhookUscita::allTenants()
            ->where('associazione_id', $associazioneId)->where('attivo', true)->get()->mapWithKeys(fn (WebhookUscita $w) => [$w->id => $w->eventi])->all());
        $interessati = array_filter(array_map(fn (array $scelti): array => array_intersect($eventi, $scelti), $webhook));
        // Di un'associazione disattivata non esce niente
        if ($interessati === [] || ! Associazione::query()->whereKey($associazioneId)->where('attiva', true)->exists()) {
            return;
        }
        $dati = $this->dati($modello);
        foreach ($interessati as $id => $suoi) {
            foreach ($suoi as $evento) {
                $this->accoda($associazioneId, $id, $evento, $dati);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $dati
     */
    public function accoda(string $associazioneId, string $webhookId, string $evento, array $dati): void
    {
        $consegna = WebhookConsegna::create([
            'associazione_id' => $associazioneId,
            'webhook_id' => $webhookId,
            'evento' => $evento,
            'contenuto' => $this->contenuto($associazioneId, $evento, $dati),
        ]);
        // Se la transazione in corso si annulla, spariscono consegna e avviso
        ConsegnaWebhook::dispatch($consegna->id)->afterCommit();
    }

    /** @param  array<string, mixed>  $dati */
    private function contenuto(string $associazioneId, string $evento, array $dati, bool $prova = false): string
    {
        return json_encode(['evento' => $evento, 'creato_il' => now()->toIso8601String(), 'associazione_id' => $associazioneId] + $this->origine() + ($prova ? ['prova' => true] : []) + ['dati' => $dati], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Prova immediata, senza coda né nuovi tentativi. Un invio a un altro
     * indirizzo non si registra: «Riprova» lo manderebbe a quello vero.
     *
     * @param  string  $evento  «prova» o uno degli eventi, con dati inventati
     * @return array{codice: int|null, errore: string|null}
     */
    public function prova(WebhookUscita $webhook, string $evento, ?string $url = null): array
    {
        $contenuto = $this->contenuto($webhook->associazione_id, $evento, $evento === 'prova' ? ['messaggio' => 'Prova dal gestionale'] : $this->dati(EsempiWebhook::modello($evento)), true);
        if ($url !== null) {
            [$risposta, $errore] = InvioFirmato::manda($url, $webhook->segreto, (string) Str::uuid(), $evento, $contenuto);

            return ['codice' => $risposta?->status(), 'errore' => $errore];
        }

        $consegna = WebhookConsegna::create(['associazione_id' => $webhook->associazione_id, 'webhook_id' => $webhook->id, 'evento' => $evento, 'contenuto' => $contenuto]);
        [$risposta, $errore] = InvioFirmato::manda($webhook->url, $webhook->segreto, $consegna->id, $evento, $contenuto);
        $consegna->update(['stato' => $errore === null ? 'consegnata' : 'fallita', 'tentativi' => 1, 'codice_http' => $risposta?->status(), 'errore' => $errore]);

        return ['codice' => $risposta?->status(), 'errore' => $errore];
    }

    /**
     * Rimanda subito le consegne non riuscite: le fallite e quelle che
     * aspettano il prossimo tentativo, che può essere tra 6 ore. Prima le meno
     * recenti: chi legge riceve gli eventi in ordine, e quelle che falliscono
     * di nuovo passano in fondo.
     */
    public function riprovaTutte(WebhookUscita $webhook): int
    {
        Cache::forget(ConsegnaWebhook::muto($webhook));
        $rimesse = 0;
        foreach ($webhook->consegne()->daRiprovare()->orderBy('updated_at')->orderBy('id')->limit(self::MASSIMO_RIPROVE)->pluck('id') as $id) {
            // Con la stessa condizione: un doppio clic non la accoda due volte
            if ($webhook->consegne()->daRiprovare()->whereKey($id)->update(['stato' => 'in_attesa', 'updated_at' => now()]) === 1) {
                ConsegnaWebhook::dispatch($id);
                $rimesse++;
            }
        }

        return $rimesse;
    }

    /**
     * Gli IP pubblici del destinatario, oppure null se l'indirizzo non è
     * ammesso. Si ricontrolla a ogni invio: il DNS può cambiare dopo il
     * salvataggio e puntare alla rete interna.
     *
     * @return list<string>|null
     */
    public static function indirizzi(string $url): ?array
    {
        $parti = parse_url($url);
        $host = (string) ($parti['host'] ?? '');
        if (($parti['scheme'] ?? '') !== 'https' || isset($parti['user']) || preg_match('/^[a-z0-9.-]*[a-z0-9]$/i', $host) !== 1) {
            return null;
        }
        $indirizzi = HostSmtpPubblico::indirizziAmmessi($host, $parti['port'] ?? 443);
        // Lista vuota: host interno ammesso solo per la posta (o test, senza DNS)
        if ($indirizzi === null || ($indirizzi === [] && ! app()->runningUnitTests())) {
            return null;
        }
        foreach ($indirizzi as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                return null;
            }
        }

        return $indirizzi;
    }

    /**
     * Opzioni per collegarsi agli IP appena controllati, senza una seconda
     * risoluzione DNS; null se l'indirizzo non è ammesso.
     *
     * @return array<string, mixed>|null
     */
    public static function connessione(string $url): ?array
    {
        $indirizzi = self::indirizzi($url);
        if ($indirizzi === null || $indirizzi === []) {
            return $indirizzi;
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        $porta = (int) (parse_url($url, PHP_URL_PORT) ?: 443);

        return ['proxy' => '', 'curl' => [CURLOPT_RESOLVE => ["$host:$porta:".implode(',', array_map(fn (string $ip) => str_contains($ip, ':') ? "[$ip]" : $ip, $indirizzi))]]];
    }

    /** Ci si può mandare un webhook o un'azione esterna? Pubblico, oppure interno e ammesso da chi gestisce il server. */
    public static function ammesso(string $url): bool
    {
        return self::interno($url) || self::indirizzi($url) !== null;
    }

    /**
     * Come connessione(), ma accetta anche gli host di WEBHOOK_HOST_PRIVATI.
     *
     * @return array<string, mixed>|null
     */
    public static function opzioni(string $url): ?array
    {
        return self::interno($url) ? ['proxy' => ''] : self::connessione($url);
    }

    private static function interno(string $url): bool
    {
        return HostInterni::ammesso($url, config('services.webhook.host_privati'));
    }

    /**
     * Da dove viene la modifica: chi scrive dall'API riconosce così le sue e
     * non risponde a sé stesso all'infinito.
     *
     * @return array<string, mixed>
     */
    private function origine(): array
    {
        if (ContestoDiSistema::attivo() || request()->route() === null) {
            return ['origine' => 'sistema'];
        }
        $client = request()->attributes->get('api_client');
        if (! $client instanceof ApiClientContext) {
            return ['origine' => 'web'];
        }

        return ['origine' => 'api'] + ($client->credenziale === null ? [] : ['credenziale' => ['tipo' => $client->credenziale->tipo, 'id' => $client->credenziale->id]]);
    }

    /** @return list<string> */
    private function eventi(Model $modello, bool $creato): array
    {
        $diventato = fn (string $campo, string $valore) => $modello->getAttribute($campo) === $valore && ($creato || $modello->wasChanged($campo));

        return array_values(array_filter(match (true) {
            // Con l'iscrizione diretta la domanda nasce già approvata: due eventi
            $modello instanceof RichiestaIscrizione => [
                $creato ? 'iscrizione.ricevuta' : null,
                $diventato('stato', RichiestaIscrizione::STATO_APPROVATA) ? 'iscrizione.approvata' : null,
                $diventato('stato', RichiestaIscrizione::STATO_RIFIUTATA) && ! in_array($modello->motivo_rifiuto, [RichiestaIscrizione::MOTIVO_SOSTITUITA, RichiestaIscrizione::MOTIVO_UNITA], true) ? 'iscrizione.rifiutata' : null,
            ],
            $modello instanceof Prenotazione => [$creato ? 'prenotazione.creata' : null, ! $creato && $diventato('stato', Prenotazione::STATO_ANNULLATA) ? 'prenotazione.annullata' : null],
            $modello instanceof Cessazione => [$creato ? 'socio.cessato' : null],
            $modello instanceof Tessera => [$creato ? 'tessera.emessa' : null],
            $modello instanceof RispostaModulo => [$creato ? 'modulo.risposta_ricevuta' : null],
            $modello instanceof Socio => [$creato ? 'socio.creato' : (array_diff(array_keys($modello->getChanges()), self::CAMPI_TECNICI) !== [] ? 'socio.aggiornato' : null)],
            $modello instanceof Quota => [$modello->data_pagamento !== null && ($creato || ($modello->wasChanged('data_pagamento') && ($modello->getPrevious()['data_pagamento'] ?? null) === null)) ? 'quota.pagata' : null],
            $modello instanceof Donazione => [$diventato('stato', Donazione::STATO_PAGATA) ? 'donazione.ricevuta' : null],
            $modello instanceof Evento => [$this->diUnEvento($modello, $creato)],
            $modello instanceof RegistrazioneProtocollo => [$creato ? 'protocollo.registrato' : null, $modello->annullata_il !== null && ! $creato && $modello->wasChanged('annullata_il') ? 'protocollo.annullato' : null],
            $modello instanceof Verbale => [$modello->approvato && ($creato || $modello->wasChanged('approvato')) ? 'verbale.approvato' : null],
            $modello instanceof RegistroArchiviato => [$creato ? 'registro.archiviato' : null],
            $modello instanceof Media => [$creato && $modello->model instanceof RegistrazioneProtocollo ? 'protocollo.allegato_aggiunto' : null],
            $modello instanceof RichiestaSegreteria => [$creato ? 'segreteria.richiesta_aperta' : null],
            // Il primo messaggio nasce con la richiesta, che ha già il suo evento
            $modello instanceof MessaggioSegreteria => [$creato && ! $modello->dalla_segreteria && ! $modello->primo() ? 'segreteria.messaggio_socio' : null],
            $modello instanceof Appuntamento => [$creato ? 'appuntamento.prenotato' : null, ! $creato && $modello->disdetto_il !== null && $modello->wasChanged('disdetto_il') ? 'appuntamento.disdetto' : null],
            default => [],
        }));
    }

    /** Un avviso solo per ogni salvataggio, e solo se l'evento si vede o si vedeva fino a un attimo prima. */
    private function diUnEvento(Evento $evento, bool $creato): ?string
    {
        $pubblicato = $evento->stato_pubblicazione === Evento::STATO_PUBBLICATO;
        $era = ! $creato && ($evento->wasChanged('stato_pubblicazione') ? ($evento->getPrevious()['stato_pubblicazione'] ?? null) === Evento::STATO_PUBBLICATO : $pubblicato);

        return match (true) {
            // Anche quando torna dal cestino
            $pubblicato && (! $era || $evento->wasChanged('deleted_at')) => 'evento.pubblicato',
            ! $era => null,
            $evento->wasChanged('annullato_at') && $evento->annullato_at !== null => 'evento.annullato',
            $evento->wasChanged('rinviato_at') && $evento->rinviato_at !== null => 'evento.rinviato',
            $evento->wasChanged(self::CAMPI_EVENTO) => 'evento.aggiornato',
            default => null,
        };
    }

    /**
     * Solo i dati che servono a riconoscere la voce: il resto si legge
     * dall'API con l'identificativo.
     *
     * @return array<string, mixed>
     */
    private function dati(Model $modello): array
    {
        $campi = match (true) {
            $modello instanceof Socio => ['numero_socio', 'nome', 'cognome', 'email', 'stato'],
            $modello instanceof Prenotazione => ['evento_id', 'stato', 'posti'],
            $modello instanceof Quota => ['socio_id', 'anno', 'importo', 'data_pagamento', 'metodo_pagamento'],
            $modello instanceof Donazione => $modello->anonimo ? ['importo'] : ['importo', 'donatore_nome', 'donatore_email'],
            // Mai il motivo: si legge dal gestionale, da chi può
            $modello instanceof Cessazione => ['socio_id', 'tipo', 'data'],
            $modello instanceof Tessera => ['socio_id', 'numero_tessera', 'anno_validita', 'data_scadenza'],
            $modello instanceof RispostaModulo => ['modulo_id', 'socio_id'],
            $modello instanceof Evento => ['titolo', 'data_evento', 'luogo', 'stato_pubblicazione', 'solo_soci'],
            $modello instanceof Annuncio => ['titolo', 'tipo', 'solo_soci', 'pubblicato_dal', 'pubblicato_al'],
            // Oggetto e corrispondente restano nel gestionale e nell'API
            $modello instanceof RegistrazioneProtocollo => ['numero_completo', 'anno', 'numero', 'verso', 'mezzo', 'data'],
            $modello instanceof Verbale => ['numero_completo', 'tipo_riunione', 'data_riunione'],
            $modello instanceof RegistroArchiviato => ['tipo', 'anno', 'lotto', 'parte', 'parti'],
            // Mai oggetto, testo e motivo: li scrive il socio, e possono essere delicati
            $modello instanceof RichiestaSegreteria => self::CAMPI_RICHIESTA,
            $modello instanceof Appuntamento => ['socio_id', 'sede_id', 'inizio', 'fine'],
            default => [],
        };

        $dati = ['id' => $modello->getKey()];
        if ($modello instanceof RichiestaIscrizione) {
            return $dati + ['stato' => $modello->stato, 'socio_id' => $modello->socio_id] + array_intersect_key($modello->dati_form ?? [], ['nome' => true, 'cognome' => true, 'email' => true]);
        }
        if ($modello instanceof Media) {
            // L'identificativo è quello della registrazione, come negli altri eventi del protocollo
            return ['id' => $modello->model_id, 'numero_completo' => $modello->model?->getAttribute('numero_completo'),
                'allegato' => ['id' => $modello->getKey(), 'dimensione' => (int) $modello->size, 'sha256' => $modello->getCustomProperty(CaricaAllegato::IMPRONTA)]];
        }
        if ($modello instanceof MessaggioSegreteria) {
            return $dati + ['richiesta_id' => $modello->richiesta_id] + ($modello->richiesta?->only(self::CAMPI_RICHIESTA) ?? []);
        }
        if ($modello instanceof Annuncio) {
            $dati['visibile'] = $modello->isPubblicato();
        }
        foreach ($campi as $campo) {
            $valore = $modello->getAttribute($campo);
            if (in_array($campo, ['data_evento', 'inizio', 'fine', 'pubblicato_dal', 'pubblicato_al'], true) && $valore instanceof \DateTimeInterface) {
                $valore = OraItaliana::istante($valore);
            }
            $dati[$campo] = $valore instanceof \DateTimeInterface ? $valore->format(in_array($campo, ['data_pagamento', 'data', 'data_scadenza', 'data_riunione'], true) ? 'Y-m-d' : 'c') : $valore;
        }

        return $dati;
    }
}

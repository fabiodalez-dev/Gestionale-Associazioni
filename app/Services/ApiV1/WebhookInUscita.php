<?php

namespace App\Services\ApiV1;

use App\Jobs\ConsegnaWebhook;
use App\Models\Associazione;
use App\Models\Donazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Rules\HostSmtpPubblico;
use App\Support\ContestoDiSistema;
use App\Support\HostInterni;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Traduce le modifiche ai dati negli eventi dei webhook e accoda le consegne.
 */
class WebhookInUscita
{
    /** Campi che cambiano con accessi e invii automatici, non con una modifica del socio */
    private const CAMPI_TECNICI = ['updated_at', 'password_hash', 'password_reset_token', 'password_reset_expires', 'rinnovo_token', 'rinnovo_token_expires', 'email_opt_out_token', 'remember_token'];

    public static function dimentica(string $associazioneId): void
    {
        Cache::forget('webhook-uscita:'.$associazioneId);
    }

    public function modificato(Model $modello, bool $creato): void
    {
        $evento = $this->evento($modello, $creato);
        $associazioneId = (string) $modello->getAttribute('associazione_id');
        if ($evento === null || $associazioneId === '') {
            return;
        }

        // In cache perché un'importazione salva migliaia di soci
        /** @var array<string, list<string>> $webhook */
        $webhook = Cache::rememberForever('webhook-uscita:'.$associazioneId, fn () => WebhookUscita::allTenants()
            ->where('associazione_id', $associazioneId)->where('attivo', true)->get()->mapWithKeys(fn (WebhookUscita $w) => [$w->id => $w->eventi])->all());
        $interessati = array_keys(array_filter($webhook, fn (array $eventi) => in_array($evento, $eventi, true)));
        // Di un'associazione disattivata non esce niente
        if ($interessati === [] || ! Associazione::query()->whereKey($associazioneId)->where('attiva', true)->exists()) {
            return;
        }
        foreach ($interessati as $id) {
            $this->accoda($associazioneId, $id, $evento, $this->dati($modello));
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
            'contenuto' => json_encode(['evento' => $evento, 'creato_il' => now()->toIso8601String(), 'associazione_id' => $associazioneId] + $this->origine() + ['dati' => $dati], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
        // Se la transazione in corso si annulla, spariscono consegna e avviso
        ConsegnaWebhook::dispatch($consegna->id)->afterCommit();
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

    private function evento(Model $modello, bool $creato): ?string
    {
        $diventato = fn (string $campo, string $valore) => $modello->getAttribute($campo) === $valore && ($creato || $modello->wasChanged($campo));

        return match (true) {
            $modello instanceof Socio => $creato ? 'socio.creato' : (array_diff(array_keys($modello->getChanges()), self::CAMPI_TECNICI) !== [] ? 'socio.aggiornato' : null),
            $modello instanceof RichiestaIscrizione => $creato ? 'iscrizione.ricevuta' : null,
            $modello instanceof Prenotazione => $creato ? 'prenotazione.creata' : null,
            $modello instanceof Quota => $modello->data_pagamento !== null && ($creato || ($modello->wasChanged('data_pagamento') && ($modello->getPrevious()['data_pagamento'] ?? null) === null)) ? 'quota.pagata' : null,
            $modello instanceof Donazione => $diventato('stato', Donazione::STATO_PAGATA) ? 'donazione.ricevuta' : null,
            $modello instanceof Evento => $diventato('stato_pubblicazione', Evento::STATO_PUBBLICATO) ? 'evento.pubblicato' : null,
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
            $modello instanceof Evento => ['titolo', 'data_evento', 'luogo'],
            default => [],
        };

        $dati = ['id' => $modello->getKey()];
        if ($modello instanceof RichiestaIscrizione) {
            return $dati + array_intersect_key($modello->dati_form ?? [], ['nome' => true, 'cognome' => true, 'email' => true]);
        }
        foreach ($campi as $campo) {
            $valore = $modello->getAttribute($campo);
            if ($campo === 'data_evento' && $valore instanceof \DateTimeInterface) {
                $valore = OraItaliana::istante($valore);
            }
            $dati[$campo] = $valore instanceof \DateTimeInterface ? $valore->format($campo === 'data_pagamento' ? 'Y-m-d' : 'c') : $valore;
        }

        return $dati;
    }
}

<?php

namespace App\Services\FrontendPubblico;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Spazio;
use App\Support\OraItaliana;
use Illuminate\Support\Str;

/**
 * Dati strutturati schema.org in JSON-LD per il mini-sito pubblico
 * (issue #40): l'associazione come NGO nella home, l'evento come Event
 * nella pagina di dettaglio.
 *
 * I metodi restituiscono array; script() toglie le chiavi vuote e produce
 * il blocco <script type="application/ld+json"> da mettere nel <head>
 * (stack "dati-strutturati" del layout pubblico).
 */
class DatiStrutturati
{
    private const CONTESTO = 'https://schema.org';

    /**
     * Usata dalla vista pubblico/home.
     *
     * @api
     *
     * @return array<string, mixed>
     */
    public function organizzazione(Associazione $associazione): array
    {
        $home = route('pubblico.home.show', $associazione->slug);

        return [
            '@context' => self::CONTESTO,
            '@type' => 'NGO',
            '@id' => $this->idOrganizzazione($associazione),
            'name' => $associazione->nome,
            'url' => $home,
            'description' => $this->testo($associazione->descrizione_pubblica),
            'email' => $associazione->email,
            'telephone' => $associazione->telefono,
            'address' => $this->indirizzo(
                $associazione->indirizzo,
                $associazione->citta,
                $associazione->provincia,
                $associazione->cap,
            ),
            'logo' => $associazione->logoUrl(),
            // Il gestionale non registra ancora i profili social dell'associazione
            'sameAs' => [],
        ];
    }

    /**
     * Usata dalla vista pubblico/eventi/show.
     *
     * @api
     *
     * @param  ?int  $postiDisponibili  null = capienza illimitata
     * @return array<string, mixed>
     */
    public function evento(Evento $evento, Associazione $associazione, ?int $postiDisponibili = null): array
    {
        $url = route('pubblico.eventi.show', ['associazione' => $associazione->slug, 'evento' => $evento->id]);
        $luogo = $this->luogo($evento);

        $dati = [
            '@context' => self::CONTESTO,
            '@type' => 'Event',
            'name' => $evento->titolo,
            'url' => $url,
            'description' => $this->testo($evento->descrizione),
            'image' => $this->urlAssoluto($evento->immagine_url),
            'startDate' => OraItaliana::istante($evento->data_evento)->toIso8601String(),
            'endDate' => $evento->data_fine === null ? null : OraItaliana::istante($evento->data_fine)->toIso8601String(),
            'eventStatus' => 'https://schema.org/'.match (true) {
                $evento->isAnnullato() => 'EventCancelled',
                $evento->isRinviato() => 'EventRescheduled',
                default => 'EventScheduled',
            },
            'previousStartDate' => $evento->isRinviato() && $evento->rinviato_dal !== null ? OraItaliana::istante($evento->rinviato_dal)->toIso8601String() : null,
            'eventAttendanceMode' => ($luogo['@type'] ?? null) === 'VirtualLocation'
                ? 'https://schema.org/OnlineEventAttendanceMode'
                : 'https://schema.org/OfflineEventAttendanceMode',
            'location' => $luogo,
            'organizer' => [
                '@type' => 'NGO',
                '@id' => $this->idOrganizzazione($associazione),
                'name' => $associazione->nome,
                'url' => route('pubblico.home.show', $associazione->slug),
            ],
        ];

        $prezzo = (float) $evento->prezzo;

        if ($prezzo > 0 || $evento->capienza !== null) {
            $dati['offers'] = [
                '@type' => 'Offer',
                'url' => $url,
                'price' => number_format($prezzo, 2, '.', ''),
                'priceCurrency' => 'EUR',
                'validFrom' => ($evento->iscrizioni_dal === null ? $evento->created_at : OraItaliana::istante($evento->iscrizioni_dal))?->toIso8601String(),
                'availability' => $this->disponibilita($evento, $postiDisponibili),
            ];
            // Con più tariffe il prezzo dell'evento è solo il più basso
            $tariffe = $evento->tariffe()->where('attiva', true)->where('extra', false)->pluck('prezzo')->map(fn ($p) => (float) $p);
            if ($tariffe->unique()->count() > 1) {
                unset($dati['offers']['price']);
                $dati['offers'] = ['@type' => 'AggregateOffer', 'lowPrice' => number_format((float) $tariffe->min(), 2, '.', ''), 'highPrice' => number_format((float) $tariffe->max(), 2, '.', ''), 'offerCount' => $tariffe->count()] + $dati['offers'];
            }
        }

        return $dati;
    }

    /**
     * Blocco <script type="application/ld+json"> senza valori vuoti. Il JSON
     * è codificato con JSON_HEX_TAG: un testo con "</script>" non chiude il
     * blocco in anticipo. Usata dalle viste pubblico/home e pubblico/eventi/show.
     *
     * @api
     *
     * @param  array<string, mixed>  $dati
     */
    public function script(array $dati): string
    {
        $json = json_encode(
            $this->senzaVuoti($dati),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR
        );

        return '<script type="application/ld+json">'.$json.'</script>';
    }

    /**
     * Toglie in modo ricorsivo null, stringhe vuote e array vuoti (anche
     * quelli rimasti vuoti dopo la pulizia, es. un indirizzo senza campi).
     *
     * @param  array<array-key, mixed>  $dati
     * @return array<array-key, mixed>
     */
    public function senzaVuoti(array $dati): array
    {
        $lista = array_is_list($dati);
        $pulito = [];

        foreach ($dati as $chiave => $valore) {
            if (is_array($valore)) {
                $valore = $this->senzaVuoti($valore);
            }

            if ($valore === null || $valore === '' || $valore === []) {
                continue;
            }

            // Un oggetto con il solo @type non dice nulla
            if (is_array($valore) && array_keys($valore) === ['@type']) {
                continue;
            }

            $pulito[$chiave] = $valore;
        }

        return $lista ? array_values($pulito) : $pulito;
    }

    protected function idOrganizzazione(Associazione $associazione): string
    {
        return route('pubblico.home.show', $associazione->slug).'#organizzazione';
    }

    /**
     * @return array<string, mixed>
     */
    protected function indirizzo(?string $via, ?string $citta, ?string $provincia, ?string $cap): array
    {
        return [
            '@type' => 'PostalAddress',
            'streetAddress' => $this->testo($via),
            'addressLocality' => $this->testo($citta),
            'addressRegion' => $this->testo($provincia),
            'postalCode' => $this->testo($cap),
            'addressCountry' => filled($via) || filled($citta) ? 'IT' : null,
        ];
    }

    /**
     * Luogo dell'evento: lo spazio (con l'indirizzo della sua sede), un
     * indirizzo web (evento online) o il testo libero del campo luogo.
     *
     * @return array<string, mixed>|null
     */
    protected function luogo(Evento $evento): ?array
    {
        $testoLuogo = $this->testo($evento->luogo);

        if ($testoLuogo !== null && preg_match('#^https?://\S+$#i', $testoLuogo) === 1) {
            return ['@type' => 'VirtualLocation', 'url' => $testoLuogo];
        }

        $spazio = $evento->spazio_id !== null ? $evento->spazio : null;

        if ($spazio instanceof Spazio) {
            $sede = $spazio->sede;

            return [
                '@type' => 'Place',
                'name' => $this->testo($spazio->nome),
                'address' => $sede !== null
                    ? $this->indirizzo($sede->indirizzo, $sede->citta, $sede->provincia, $sede->cap)
                    : $testoLuogo,
            ];
        }

        if ($testoLuogo === null) {
            return null;
        }

        return ['@type' => 'Place', 'name' => $testoLuogo, 'address' => $testoLuogo];
    }

    protected function disponibilita(Evento $evento, ?int $postiDisponibili): string
    {
        if ($evento->capienza === null) {
            return 'https://schema.org/InStock';
        }

        return ($postiDisponibili ?? $evento->postiDisponibili() ?? 0) <= 0
            ? 'https://schema.org/SoldOut'
            : 'https://schema.org/LimitedAvailability';
    }

    /**
     * Testo semplice: senza tag, spazi e a capo compattati.
     */
    protected function testo(?string $valore): ?string
    {
        if ($valore === null) {
            return null;
        }

        $testo = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($valore), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return $testo === '' ? null : Str::limit($testo, 5000, '…');
    }

    protected function urlAssoluto(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        return preg_match('#^https?://#i', (string) $url) === 1 ? (string) $url : url((string) $url);
    }
}

<?php

namespace App\Services\EventiVita;

use App\Models\Associazione;
use App\Models\Evento;
use App\Support\OraItaliana;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Export iCalendar (RFC 5545) degli eventi (f.7 del piano Vita sociale):
 * .ics del singolo evento e feed calendario.ics degli eventi aperti a tutti.
 *
 * Date in UTC (suffisso Z), testo con escaping RFC (\\ \; \, \n) e line
 * folding a 75 ottetti: compatibile con Google Calendar / Apple Calendar
 * / Outlook senza dipendenze esterne. Il feed personale (issue #38) usa
 * vcalendar() con voci neutre (VoceCalendario), anche giornaliere
 * (DTSTART;VALUE=DATE).
 */
class IcsService
{
    /**
     * Contenuto .ics di un singolo evento.
     */
    public function evento(Evento $evento, ?Associazione $associazione = null): string
    {
        return $this->calendario(collect([$evento]), $associazione);
    }

    /**
     * Feed .ics di una collezione di eventi (es. i pubblicati del tenant).
     *
     * @param  Collection<int, Evento>  $eventi
     */
    public function calendario(Collection $eventi, ?Associazione $associazione = null): string
    {
        return $this->vcalendar(
            $eventi->map(fn (Evento $evento) => $this->voceEvento($evento, $associazione)),
            $associazione !== null ? 'Eventi '.$associazione->nome : null
        );
    }

    /**
     * VCALENDAR da voci neutre (issue #38: feed personale con turni,
     * riunioni, scadenze…). Righe separate da CRLF, piegate a 75 ottetti.
     *
     * @param  iterable<VoceCalendario>  $voci
     */
    public function vcalendar(iterable $voci, ?string $nomeCalendario = null): string
    {
        $righe = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Gestione Associazioni//Eventi//IT',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
        ];

        if (filled($nomeCalendario)) {
            $righe[] = 'X-WR-CALNAME:'.$this->escape((string) $nomeCalendario);
        }

        foreach ($voci as $voce) {
            $righe = array_merge($righe, $this->vevent($voce));
        }

        $righe[] = 'END:VCALENDAR';

        return implode("\r\n", array_map($this->fold(...), $righe))."\r\n";
    }

    /**
     * Nome file suggerito per il download del singolo evento.
     */
    public function filename(Evento $evento): string
    {
        $slug = str($evento->titolo ?: 'evento')->slug()->limit(60, '');

        return ($slug->isEmpty() ? 'evento' : (string) $slug).'.ics';
    }

    /**
     * Dominio usato come suffisso degli UID (RFC 5545 §3.8.4.7).
     */
    public function dominioUid(): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : 'localhost';
    }

    /**
     * Voce di calendario di un Evento (URL pubblico se il sito è acceso: a
     * sito spento la scheda dell'evento risponde 404).
     */
    public function voceEvento(Evento $evento, ?Associazione $associazione = null): VoceCalendario
    {
        $url = null;

        if ($associazione !== null && filled($associazione->slug) && $associazione->isVisibilePubblicamente()) {
            $url = route('pubblico.eventi.show', [
                'associazione' => $associazione->slug,
                'evento' => $evento->id,
            ]);
        }

        return new VoceCalendario(
            uid: $evento->id.'@'.$this->dominioUid(),
            inizio: $evento->data_evento,
            // Non tutti i calendari mostrano STATUS: lo dice anche il titolo
            titolo: ($evento->isAnnullato() ? 'Annullato: ' : '').$evento->titolo,
            fine: $evento->data_fine,
            luogo: filled($evento->luogo) ? (string) $evento->luogo : null,
            url: $url,
            descrizione: filled($evento->descrizione) ? (string) $evento->descrizione : null,
            aggiornatoIl: $evento->updated_at,
            revisione: (int) $evento->revisione,
            annullata: $evento->isAnnullato(),
            geo: $evento->coordinate() === null ? null : $evento->latitudine.';'.$evento->longitudine,
        );
    }

    /**
     * @return list<string>
     */
    protected function vevent(VoceCalendario $voce): array
    {
        $righe = [
            'BEGIN:VEVENT',
            'UID:'.$voce->uid,
            'DTSTAMP:'.$this->utc($voce->aggiornatoIl ?? now()),
            'SEQUENCE:'.$voce->revisione,
        ];

        if ($voce->annullata) {
            $righe[] = 'STATUS:CANCELLED';
        }

        if ($voce->giornaliero) {
            $inizio = Carbon::parse($voce->inizio)->startOfDay();
            $fine = $voce->fine !== null ? Carbon::parse($voce->fine)->startOfDay() : $inizio->copy();

            if ($fine->lt($inizio)) {
                $fine = $inizio->copy();
            }

            // Il DTEND di un evento giornaliero è esclusivo: il giorno dopo l'ultimo
            $righe[] = 'DTSTART;VALUE=DATE:'.$inizio->format('Ymd');
            $righe[] = 'DTEND;VALUE=DATE:'.$fine->addDay()->format('Ymd');
        } else {
            $righe[] = 'DTSTART:'.$this->utc(OraItaliana::istante($voce->inizio));

            if ($voce->fine !== null) {
                $righe[] = 'DTEND:'.$this->utc(OraItaliana::istante($voce->fine));
            }
        }

        $righe[] = 'SUMMARY:'.$this->escape($voce->titolo);

        if (filled($voce->descrizione)) {
            $righe[] = 'DESCRIPTION:'.$this->escape((string) $voce->descrizione);
        }

        if (filled($voce->luogo)) {
            $righe[] = 'LOCATION:'.$this->escape((string) $voce->luogo);
        }

        if ($voce->geo !== null) {
            // Due numeri separati da «;»: qui il punto e virgola non si protegge
            $righe[] = 'GEO:'.$voce->geo;
        }

        if (filled($voce->url)) {
            $righe[] = 'URL:'.$voce->url;
        }

        $righe[] = 'END:VEVENT';

        return $righe;
    }

    /**
     * Data/ora in UTC nel formato iCalendar (es. 20260612T180000Z).
     */
    protected function utc(\DateTimeInterface $data): string
    {
        return Carbon::instance(Carbon::parse($data))
            ->utc()
            ->format('Ymd\THis\Z');
    }

    /**
     * Escaping del testo per le proprietà iCalendar (RFC 5545 §3.3.11).
     */
    protected function escape(string $testo): string
    {
        $testo = str_replace(["\r\n", "\r"], "\n", $testo);

        return str_replace(
            ['\\', ';', ',', "\n"],
            ['\\\\', '\;', '\,', '\n'],
            $testo
        );
    }

    /**
     * Line folding: le righe oltre i 75 ottetti continuano su una nuova
     * riga preceduta da uno spazio (RFC 5545 §3.1), senza spezzare i
     * caratteri multibyte.
     */
    protected function fold(string $riga): string
    {
        if (strlen($riga) <= 75) {
            return $riga;
        }

        $pezzi = [];
        $corrente = '';

        foreach (mb_str_split($riga) as $carattere) {
            // 74 per lasciare spazio allo spazio iniziale delle continuazioni
            if (strlen($corrente) + strlen($carattere) > 74) {
                $pezzi[] = $corrente;
                $corrente = '';
            }

            $corrente .= $carattere;
        }

        // L'ultimo pezzo è sempre non vuoto: ogni flush è seguito da un append
        $pezzi[] = $corrente;

        return implode("\r\n ", $pezzi);
    }
}

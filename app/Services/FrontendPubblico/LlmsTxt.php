<?php

namespace App\Services\FrontendPubblico;

use App\Models\Associazione;
use App\Models\Evento;
use App\Support\OraItaliana;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * llms.txt (https://llmstxt.org) della piattaforma e del mini-sito di ogni
 * associazione (issue #42): un riassunto in Markdown, pensato per i
 * modelli linguistici, con i link alle pagine pubbliche.
 *
 * Il Markdown si costruisce come stringa e non con Blade: i testi degli
 * utenti passano da testo() (niente tag né a capo) e, dentro i link, da
 * etichetta() (escape di [ e ]), così non possono rompere la struttura.
 */
class LlmsTxt
{
    /** Eventi futuri elencati al massimo. */
    public const MAX_EVENTI = 20;

    public function associazione(Associazione $associazione): string
    {
        $slug = $associazione->slug;
        $righe = ['# '.$this->testo($associazione->nome), ''];

        $descrizione = $this->testo($associazione->descrizione_pubblica);
        if ($descrizione !== '') {
            $righe[] = '> '.Str::limit($descrizione, 500, '…');
            $righe[] = '';
        }

        $luogo = $this->testo(trim($associazione->citta.(filled($associazione->provincia) ? ' ('.$associazione->provincia.')' : '')));
        if ($luogo !== '') {
            $righe[] = 'Sede: '.$luogo.'.';
            $righe[] = '';
        }

        $righe[] = '## Come iscriversi';
        $righe[] = '';
        if ($associazione->iscrizioni()->iscrizioni_socio_aperte && Route::has('pubblico.iscriviti')) {
            $righe[] = $this->link('Diventa socio', route('pubblico.iscriviti', $slug), 'modulo di iscrizione all\'associazione');
        } else {
            $righe[] = '- Le iscrizioni dei nuovi soci al momento sono chiuse.';
        }
        if (Route::has('pubblico.registrazione')) {
            $righe[] = $this->link('Crea un account', route('pubblico.registrazione', $slug), 'per prenotare gli eventi');
        }
        $righe[] = '';

        $eventi = Evento::query()
            ->withoutGlobalScope('sede')
            ->forAssociazione($associazione->id)
            ->pubblici()
            ->nonAnnullati()
            ->where('data_evento', '>=', OraItaliana::adesso())
            ->orderBy('data_evento')
            ->limit(self::MAX_EVENTI)
            ->get();

        $righe[] = '## Prossimi eventi';
        $righe[] = '';
        if ($eventi->isEmpty()) {
            $righe[] = '- Nessun evento in programma.';
        }
        foreach ($eventi as $evento) {
            $dettagli = $evento->data_evento->format('d/m/Y H:i');
            if (filled($evento->luogo)) {
                $dettagli .= ', '.$this->testo($evento->luogo);
            }

            $righe[] = $this->link(
                (string) $evento->titolo,
                route('pubblico.eventi.show', ['associazione' => $slug, 'evento' => $evento->id]),
                $dettagli
            );
        }
        $righe[] = '';

        $righe[] = '## Pagine';
        $righe[] = '';
        $pagine = [
            'pubblico.home.show' => ['Home', 'presentazione dell\'associazione'],
            'pubblico.eventi.index' => ['Eventi', 'catalogo degli eventi con prenotazione'],
            'pubblico.calendario' => ['Calendario', 'calendario mensile degli eventi'],
            'pubblico.calendario.ics' => ['Calendario iCalendar', 'feed .ics da aggiungere al proprio calendario'],
            'pubblico.novita' => ['Novità', 'comunicazioni pubbliche'],
            'pubblico.feed' => ['Feed RSS', 'eventi e novità in RSS'],
            'pubblico.trasparenza' => ['Trasparenza', 'documenti pubblici'],
            'pubblico.dona.show' => ['Sostienici', 'donazioni'],
        ];
        foreach ($pagine as $rotta => [$titolo, $nota]) {
            if (Route::has($rotta)) {
                $righe[] = $this->link($titolo, route($rotta, $slug), $nota);
            }
        }

        return implode("\n", $righe)."\n";
    }

    public function piattaforma(): string
    {
        $righe = [
            '# '.$this->testo((string) config('app.name')),
            '',
            '> Piattaforma di gestione per associazioni: ogni associazione ha un mini-sito pubblico con eventi, prenotazioni e iscrizioni.',
            '',
            '## Associazioni',
            '',
        ];

        $associazioni = Associazione::query()
            ->visibiliPubblicamente()
            ->whereNotNull('slug')
            ->orderBy('nome')
            ->get();

        if ($associazioni->isEmpty()) {
            $righe[] = '- Nessuna associazione con il mini-sito pubblico.';
        }

        foreach ($associazioni as $associazione) {
            $nota = Str::limit($this->testo($associazione->descrizione_pubblica), 200, '…');
            $righe[] = $this->link((string) $associazione->nome, route('pubblico.home.show', $associazione->slug), $nota);

            if (Route::has('pubblico.llms')) {
                $righe[] = '  - llms.txt: '.route('pubblico.llms', $associazione->slug);
            }
        }

        return implode("\n", $righe)."\n";
    }

    /**
     * Voce di elenco Markdown "- [etichetta](url): nota".
     */
    protected function link(string $etichetta, string $url, ?string $nota = null): string
    {
        $riga = '- ['.$this->etichetta($etichetta).']('.$this->url($url).')';
        $nota = $this->testo($nota);

        return $nota !== '' ? $riga.': '.$nota : $riga;
    }

    /**
     * Testo su una riga sola: senza tag, entità decodificate, spazi e a
     * capo compattati.
     */
    protected function testo(?string $valore): string
    {
        if ($valore === null) {
            return '';
        }

        $testo = html_entity_decode(strip_tags($valore), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $testo));
    }

    /** Testo di un link: le parentesi quadre non chiudono il link in anticipo. */
    protected function etichetta(string $valore): string
    {
        return str_replace(['\\', '[', ']'], ['\\\\', '\\[', '\\]'], $this->testo($valore));
    }

    /** URL di un link: spazi e parentesi tonde codificati. */
    protected function url(string $url): string
    {
        return str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $url);
    }
}

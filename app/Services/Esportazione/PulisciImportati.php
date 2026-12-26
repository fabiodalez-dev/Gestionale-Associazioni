<?php

namespace App\Services\Esportazione;

use App\Http\Controllers\Struttura\ConfigurazioniController;
use App\Http\Controllers\Struttura\ModuliController;
use App\Services\Email\EmailHtmlSanitizer;
use Mews\Purifier\Facades\Purifier;

/**
 * Le regole che le pagine applicano quando si salva, rifatte sulle righe di un
 * archivio: l'HTML passa dagli stessi filtri e i link che eseguono codice si
 * tolgono.
 */
class PulisciImportati
{
    /** Colonne mostrate come HTML: con il filtro delle email o con questi tag. */
    public const HTML = [
        'annunci.corpo_html' => null,
        'email_templates.corpo_html' => null,
        'associazioni.privacy_policy_html' => ConfigurazioniController::PRIVACY_HTML_ALLOWED,
        'versioni_testo.testo' => ConfigurazioniController::PRIVACY_HTML_ALLOWED,
    ];

    /** «data:» conta solo se segue un tipo di file: un testo può cominciare con «Data: …». */
    private const LINK_ATTIVO = '#^(?:javascript:|vbscript:|data:(?:(?:text|image|application|audio|video|font|model|message|multipart)/|[;,]))#i';

    public function __construct(private readonly EmailHtmlSanitizer $email) {}

    /**
     * @param  array<string, mixed>  $riga
     * @return array<string, mixed>
     */
    public function riga(string $tabella, array $riga): array
    {
        foreach ($riga as $colonna => $valore) {
            if (! is_string($valore) || $valore === '') {
                continue;
            }
            if (array_key_exists($tabella.'.'.$colonna, self::HTML)) {
                $tag = self::HTML[$tabella.'.'.$colonna];
                $riga[$colonna] = $tag === null ? $this->email->clean($valore) : Purifier::clean($valore, ['HTML.Allowed' => $tag]);
            } elseif ($this->linkAttivo($valore) || (preg_match('/(^|_)(url|sito)$/', $colonna) === 1 && preg_match('#^(?!https?:)[a-z][a-z0-9+.-]*:#i', $this->compatto($valore)) === 1)) {
                $riga[$colonna] = '';
            } elseif (in_array(ltrim($valore)[0] ?? '', ['{', '[', '"'], true)) {
                $riga[$colonna] = $this->json($valore);
            }
        }
        if ($tabella === 'settings' && str_ends_with((string) ($riga['name'] ?? ''), '_html')) {
            $html = json_decode((string) ($riga['payload'] ?? 'null'), true);
            $riga['payload'] = json_encode(is_string($html) ? Purifier::clean($html, ['HTML.Allowed' => ModuliController::INTRO_HTML_ALLOWED]) : null, JSON_THROW_ON_ERROR);
        }

        return $riga;
    }

    private function linkAttivo(string $valore): bool
    {
        return preg_match(self::LINK_ATTIVO, $this->compatto($valore)) === 1;
    }

    /** I browser ignorano spazi e caratteri di controllo dentro lo schema di un link. */
    private function compatto(string $valore): string
    {
        return (string) preg_replace('/[\x00-\x20]+/', '', $valore);
    }

    /** Riscrive il testo solo se c'era qualcosa da togliere. */
    private function json(string $testo): string
    {
        $dati = json_decode($testo, true);
        $tolti = 0;
        $pulisci = function (mixed &$valore) use (&$tolti): void {
            if (is_string($valore) && $this->linkAttivo($valore)) {
                $valore = '';
                $tolti++;
            }
        };
        if (is_array($dati)) {
            array_walk_recursive($dati, $pulisci);
        } else {
            $pulisci($dati);
        }

        return $tolti === 0 ? $testo : json_encode($dati, JSON_THROW_ON_ERROR);
    }
}

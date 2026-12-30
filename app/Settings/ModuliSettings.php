<?php

namespace App\Settings;

use App\Services\FrontendPubblico\LinguaSito;
use Illuminate\Support\Str;

/**
 * Aspetto e contenuto dei moduli pubblici dell'associazione (preiscrizione,
 * iscrizione online, informativa privacy, mini-sito): colore, logo, testi,
 * consensi aggiuntivi e campi mostrati nella preiscrizione.
 */
class ModuliSettings extends ImpostazioniAssociazione
{
    public const COLORE_DEFAULT = '#0D9488';

    /** Campi anagrafici che si possono nascondere nella preiscrizione. */
    public const CAMPI_NASCONDIBILI = ['telefono', 'data_nascita', 'codice_fiscale', 'indirizzo', 'citta', 'provincia', 'cap'];

    public string $colore_primario;

    public bool $mostra_logo;

    public ?string $titolo_preiscrizione;

    /** HTML già purificato in scrittura. */
    public ?string $intro_preiscrizione_html;

    public ?string $messaggio_conferma;

    /** Consensi aggiuntivi: elenco di chiave, testo, obbligatorio, link_url. */
    public ?array $consensi;

    /** Campi anagrafici nascosti nella preiscrizione. */
    public ?array $campi_nascosti_preiscrizione;

    /** Id dei campi personalizzati mostrati nella preiscrizione (null = tutti). */
    public ?array $campi_personalizzati_preiscrizione;

    /** Lingue del sito oltre all'italiano (null = solo italiano). */
    public ?array $lingue;

    /** Sito dell'associazione: l'unico a cui il modulo di iscrizione può rimandare. */
    public ?string $sito_web;

    /** Pagina con la dichiarazione di accessibilità o dove segnalare un ostacolo, in fondo al sito pubblico. */
    public ?string $dichiarazione_accessibilita;

    /** Id del documento pubblico mostrato come statuto nei moduli (DocumentiModulo). */
    public ?string $documento_statuto;

    /** Chi compila deve accettare lo statuto? */
    public bool $accetta_statuto;

    /** Il calendario .ics degli eventi resta aperto anche con il sito pubblico spento? */
    public bool $calendario_aperto;

    /** Id del documento pubblico che nei moduli sostituisce la pagina dell'informativa. */
    public ?string $documento_informativa;

    public static function group(): string
    {
        return 'moduli';
    }

    public static function colonne(): array
    {
        return [];
    }

    /**
     * @return list<array{chiave: string, testo: string, obbligatorio: bool, link_url: ?string}>
     */
    public function elencoConsensi(): array
    {
        return array_values($this->consensi ?? []);
    }

    public function campoVisibile(string $campo): bool
    {
        return ! in_array($campo, $this->campi_nascosti_preiscrizione ?? [], true);
    }

    /** Testo bianco o scuro, in base alla luminosità del colore. */
    public function coloreTesto(): string
    {
        // I pulsanti con il colore di partenza hanno il fondo più scuro di design-system.css (#0B7C72)
        $fondo = $this->coloreDiPartenza() ? [11, 124, 114] : $this->rgb();
        foreach (['#FFFFFF' => [255, 255, 255], '#1F2937' => [31, 41, 55]] as $testo => $rgb) {
            if (self::contrasto($fondo, $rgb) >= 4.5) {
                return $testo;
            }
        }

        // Su un fondo dove il bianco non arriva a 4,5:1 il nero ci arriva sempre
        return '#000000';
    }

    /** Finché il colore è quello di partenza valgono i toni di design-system.css, già a posto nei due temi. */
    public function coloreDiPartenza(): bool
    {
        return $this->colore_primario === self::COLORE_DEFAULT;
    }

    /**
     * Il colore per link e testi: scurito, o schiarito nel tema scuro, quanto
     * basta a leggerlo (4,5:1) su ogni sfondo, compreso quello tinto.
     */
    public function coloreLeggibile(bool $scuro = false): string
    {
        $verso = $scuro ? [255, 255, 255] : [0, 0, 0];
        // Lo sfondo pieno meno favorevole e quello tinto (--ds-hover, --ds-accent-subtle)
        $sfondi = $scuro
            ? [[37, 41, 50], self::mescola($this->rgb(), [37, 41, 50], 0.84)]
            : [[238, 240, 243], self::mescola($this->rgb(), [255, 255, 255], 0.88)];
        $quota = $scuro ? 0.0 : 0.18;
        do {
            $colore = self::mescola($this->rgb(), $verso, $quota);
            $quota += 0.02;
        } while ($quota < 1 && min(self::contrasto($colore, $sfondi[0]), self::contrasto($colore, $sfondi[1])) < 4.6);

        return sprintf('#%02X%02X%02X', ...$colore);
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $da
     * @param  array{0: int, 1: int, 2: int}  $verso
     * @return array{0: int, 1: int, 2: int}
     */
    private static function mescola(array $da, array $verso, float $quota): array
    {
        $canale = fn (int $i): int => (int) round($da[$i] + ($verso[$i] - $da[$i]) * $quota);

        return [$canale(0), $canale(1), $canale(2)];
    }

    /**
     * Rapporto di contrasto WCAG.
     *
     * @param  array{0: int, 1: int, 2: int}  $a
     * @param  array{0: int, 1: int, 2: int}  $b
     */
    private static function contrasto(array $a, array $b): float
    {
        $luminanza = function (array $colore): float {
            [$r, $g, $b] = array_map(fn (int $x): float => $x / 255 <= 0.04045 ? $x / 255 / 12.92 : (($x / 255 + 0.055) / 1.055) ** 2.4, $colore);

            return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
        };

        return (max($luminanza($a), $luminanza($b)) + 0.05) / (min($luminanza($a), $luminanza($b)) + 0.05);
    }

    /** "r, g, b" per le variabili --bs-*-rgb di Bootstrap. */
    public function coloreRgb(): string
    {
        return implode(', ', $this->rgb());
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function rgb(): array
    {
        $hex = ltrim($this->colore_primario, '#');

        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    protected static function normalizza(array $valori): array
    {
        $colore = (string) ($valori['colore_primario'] ?? '');
        $testo = fn (string $k) => filled($valori[$k] ?? null) ? trim((string) $valori[$k]) : null;

        $consensi = [];
        foreach ((array) ($valori['consensi'] ?? []) as $consenso) {
            $testoConsenso = trim((string) ($consenso['testo'] ?? ''));
            if ($testoConsenso === '') {
                continue;
            }
            $chiave = Str::slug((string) ($consenso['chiave'] ?? '')) ?: Str::slug(Str::limit($testoConsenso, 40, ''));
            $link = trim((string) ($consenso['link_url'] ?? ''));
            $consensi[$chiave] = [
                'chiave' => $chiave,
                'testo' => Str::limit($testoConsenso, 500, ''),
                'obbligatorio' => filter_var($consenso['obbligatorio'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'link_url' => preg_match('~^https?://~i', $link) ? $link : null,
            ];
        }

        $nascosti = array_values(array_intersect(self::CAMPI_NASCONDIBILI, (array) ($valori['campi_nascosti_preiscrizione'] ?? [])));
        $personalizzati = $valori['campi_personalizzati_preiscrizione'] ?? null;
        $lingue = array_values(array_intersect(array_keys(LinguaSito::LINGUE), (array) ($valori['lingue'] ?? [])));

        return [
            'colore_primario' => preg_match('/^#[0-9a-fA-F]{6}$/', $colore) === 1 ? strtoupper($colore) : self::COLORE_DEFAULT,
            'mostra_logo' => filter_var($valori['mostra_logo'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'titolo_preiscrizione' => $testo('titolo_preiscrizione'),
            'intro_preiscrizione_html' => $testo('intro_preiscrizione_html'),
            'messaggio_conferma' => $testo('messaggio_conferma'),
            'consensi' => $consensi === [] ? null : array_values($consensi),
            'campi_nascosti_preiscrizione' => $nascosti === [] ? null : $nascosti,
            'campi_personalizzati_preiscrizione' => is_array($personalizzati) ? array_values(array_map('strval', $personalizzati)) : null,
            'lingue' => $lingue === [] ? null : $lingue,
            'sito_web' => preg_match('~^https?://[^\s\\\\@]+$~i', (string) $testo('sito_web')) === 1 ? $testo('sito_web') : null,
            'dichiarazione_accessibilita' => preg_match('~^https?://[^\s\\\\@]+$~i', (string) $testo('dichiarazione_accessibilita')) === 1 ? $testo('dichiarazione_accessibilita') : null,
            'documento_statuto' => $testo('documento_statuto'),
            'accetta_statuto' => filter_var($valori['accetta_statuto'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'documento_informativa' => $testo('documento_informativa'),
            'calendario_aperto' => filter_var($valori['calendario_aperto'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}

<?php

namespace App\Services\Tessere\Disegno;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Disegno della tessera formato carta (issue #209): cosa può contenere e con
 * quali limiti. Il JSON del browser non si salva mai com'è: valida() lo
 * ricostruisce chiave per chiave, quindi CSS, HTML e percorsi non passano.
 *
 * Misure in millimetri sulla CR80, dall'angolo in alto a sinistra. L'ordine
 * degli elementi è quello di stampa: l'ultimo sta davanti.
 *
 * @phpstan-type Elemento array<string, string|float|bool>
 * @phpstan-type Lato array{colore: string, immagine: string|null, elementi: list<Elemento>}
 * @phpstan-type Disegno array{fronte: Lato, retro: Lato|null}
 */
final class DisegnoTessera
{
    /** Carta CR80 (ISO/IEC 7810 ID-1), in mm. */
    public const LARGHEZZA = 85.6;

    public const ALTEZZA = 53.98;

    /** Elementi per lato: con cento tessere nello stesso PDF pesano sulla memoria. */
    public const MAX_ELEMENTI = 30;

    /** Byte del JSON inviato dall'editor. */
    public const MAX_BYTE = 60_000;

    /** Lato minimo del QR in mm: sotto, i moduli scendono sotto il quarto di millimetro. */
    public const QR_MINIMO = 16.0;

    /**
     * Dati che si possono stampare. Codice fiscale, indirizzo e contatti non
     * ci sono di proposito: la tessera si mostra e si perde facilmente. Restano
     * disponibili nel testo del modello, stampato sull'A4.
     */
    public const CAMPI = [
        'nome_completo' => 'Nome completo',
        'nome' => 'Nome',
        'cognome' => 'Cognome',
        'numero_socio' => 'Numero socio',
        'numero_socio_breve' => 'Numero socio senza zeri iniziali',
        'numero_tessera' => 'Numero tessera',
        'anno' => 'Anno',
        'data_scadenza' => 'Scadenza',
        'data_emissione' => 'Data di emissione',
        'tipo_socio' => 'Tipo di socio',
        'categoria' => 'Categoria',
        'associazione' => 'Nome dell\'associazione',
    ];

    /** Limiti numerici, gli stessi dei campi dell'editor. */
    public const LIMITI = [
        'x' => [-10, 85],
        'y' => [-10, 53],
        'w' => [0.2, 110],
        'h' => [0.2, 80],
        'dimensione' => [4, 40],
    ];

    public const MAX_TESTO = 300;

    public const MAX_PREFISSO = 40;

    private const TIPI = ['campo', 'testo', 'logo', 'foto', 'qr', 'forma'];

    /**
     * Disegno ripulito, pronto da salvare.
     *
     * @param  list<string>|null  $immagini  sfondi del modello; null = non si controlla che ci siano
     * @return Disegno
     *
     * @throws ValidationException
     */
    public static function valida(mixed $dati, ?array $immagini = null): array
    {
        if (! is_array($dati)) {
            throw ValidationException::withMessages(['disegno' => 'Il disegno non è leggibile.']);
        }

        return [
            'fronte' => self::lato($dati['fronte'] ?? null, 'Fronte', $immagini),
            'retro' => ($dati['retro'] ?? null) === null ? null : self::lato($dati['retro'], 'Retro', $immagini),
        ];
    }

    /**
     * Disegno letto dal database, null se manca o non è valido (può arrivare
     * da un archivio importato): in quel caso si stampa la tessera classica.
     *
     * @return Disegno|null
     */
    public static function leggi(mixed $dati): ?array
    {
        try {
            return $dati === null ? null : self::valida($dati);
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * Nomi degli sfondi usati da un disegno.
     *
     * @param  Disegno|null  $disegno
     * @return list<string>
     */
    public static function immagini(?array $disegno): array
    {
        return array_values(array_filter([$disegno['fronte']['immagine'] ?? null, $disegno['retro']['immagine'] ?? null]));
    }

    /**
     * @param  list<string>|null  $immagini
     * @return Lato
     */
    private static function lato(mixed $lato, string $nome, ?array $immagini): array
    {
        $dati = self::controlla(is_array($lato) ? $lato : [], [
            'colore' => ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'immagine' => ['nullable', 'string', 'regex:/\A[a-z0-9-]{1,80}\.jpg\z/', ...($immagini === null ? [] : [Rule::in($immagini)])],
            'elementi' => ['present', 'array', 'list', 'max:'.self::MAX_ELEMENTI],
        ], $nome);

        $elementi = [];
        foreach ($dati['elementi'] as $i => $elemento) {
            $elementi[] = self::elemento($elemento, $nome.', elemento '.($i + 1));
        }

        return ['colore' => strtolower($dati['colore']), 'immagine' => $dati['immagine'] ?? null, 'elementi' => $elementi];
    }

    /** @return Elemento */
    private static function elemento(mixed $elemento, string $nome): array
    {
        $elemento = is_array($elemento) ? $elemento : [];
        $tipo = $elemento['tipo'] ?? null;
        if (! in_array($tipo, self::TIPI, true)) {
            throw ValidationException::withMessages(['disegno' => $nome.': tipo sconosciuto.']);
        }

        $numero = fn (string $chiave): array => ['required', self::numero(...), 'numeric', 'between:'.implode(',', self::LIMITI[$chiave])];
        $regole = ['x' => $numero('x'), 'y' => $numero('y'), 'w' => $numero('w'), 'bloccato' => ['nullable', 'boolean:strict']];
        if ($tipo === 'campo' || $tipo === 'testo') {
            $regole += [
                'dimensione' => $numero('dimensione'),
                'colore' => ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
                'grassetto' => ['nullable', 'boolean:strict'],
                'maiuscolo' => ['nullable', 'boolean:strict'],
                'allinea' => ['required', 'string', Rule::in(['left', 'center', 'right'])],
            ];
            $regole += $tipo === 'campo'
                ? ['campo' => ['required', 'string', Rule::in(array_keys(self::CAMPI))], 'prefisso' => ['nullable', 'string', 'max:'.self::MAX_PREFISSO]]
                : ['testo' => ['required', 'string', 'max:'.self::MAX_TESTO]];
        } elseif ($tipo === 'qr') {
            // Fuori dalla carta o troppo piccolo non si legge
            $regole['w'][3] = 'between:'.self::QR_MINIMO.','.self::ALTEZZA;
            $lato = is_numeric($elemento['w'] ?? null) ? (float) $elemento['w'] : 0;
            $regole['x'][3] = 'between:0,'.round(self::LARGHEZZA - $lato, 2);
            $regole['y'][3] = 'between:0,'.round(self::ALTEZZA - $lato, 2);
        } else {
            $regole['h'] = $numero('h');
            if ($tipo === 'forma') {
                $regole['colore'] = ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
            }
        }

        $dati = self::controlla($elemento, $regole, $nome);
        $pulito = ['tipo' => $tipo];
        foreach (array_keys($regole) as $chiave) {
            $valore = $dati[$chiave] ?? null;
            $pulito[$chiave] = match (true) {
                isset(self::LIMITI[$chiave]) => round((float) $valore, $chiave === 'dimensione' ? 1 : 2),
                $chiave === 'bloccato', $chiave === 'grassetto', $chiave === 'maiuscolo' => (bool) $valore,
                $chiave === 'colore' => strtolower((string) $valore),
                // Gli a capo del testo libero restano, gli altri caratteri di controllo no
                $chiave === 'testo', $chiave === 'prefisso' => (string) preg_replace('/[^\P{C}\n]/u', '', (string) $valore),
                default => (string) $valore,
            };
        }

        return $pulito;
    }

    /**
     * Il numero socio come si legge su certe tessere: "042" → "42", "000" → "0".
     * Se ci sono lettere o barre resta com'è. Serve solo alla grafica: "42" e "042" possono essere due soci diversi.
     */
    public static function numeroBreve(string $numero): string
    {
        return (string) preg_replace('/^0+(?=\d+\z)/', '', $numero);
    }

    /** Nel JSON le misure sono numeri: una stringa come "1e1" non passa. */
    private static function numero(string $attributo, mixed $valore, \Closure $errore): void
    {
        if (! is_int($valore) && ! is_float($valore)) {
            $errore('Una misura non è un numero.');
        }
    }

    /**
     * @param  array<mixed>  $dati
     * @param  array<string, list<mixed>>  $regole
     * @return array<string, mixed>
     */
    private static function controlla(array $dati, array $regole, string $nome): array
    {
        $validatore = Validator::make($dati, $regole, [
            'immagine.in' => 'l\'immagine di sfondo non c\'è più, caricala di nuovo',
            'elementi.max' => 'al massimo '.self::MAX_ELEMENTI.' elementi',
            'colore.regex' => 'il colore non è valido',
            'testo.required' => 'scrivi il testo o elimina l\'elemento',
        ], [
            'x' => 'distanza da sinistra', 'y' => 'distanza dall\'alto', 'w' => 'larghezza', 'h' => 'altezza',
            'dimensione' => 'dimensione del testo', 'prefisso' => 'testo prima del dato',
        ]);
        if ($validatore->fails()) {
            throw ValidationException::withMessages(['disegno' => $nome.': '.$validatore->errors()->first()]);
        }

        return $validatore->validated();
    }
}

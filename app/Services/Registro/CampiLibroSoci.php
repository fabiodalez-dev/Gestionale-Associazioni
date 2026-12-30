<?php

namespace App\Services\Registro;

use Illuminate\Http\Request;

/**
 * Campi dell'export del libro soci (#207), gli stessi per PDF ed Excel.
 * Progressivo con anno, cognome, nome e data di ammissione ci sono sempre:
 * senza, una riga non si riconosce.
 */
class CampiLibroSoci
{
    /** Campi che si possono togliere, nell'ordine dell'export. */
    public const CAMPI = [
        'numero_socio' => 'Numero socio',
        'codice_fiscale' => 'Codice fiscale',
        'data_nascita' => 'Data di nascita',
        'indirizzo' => 'Indirizzo',
        'tipo_socio' => 'Tipo socio (solo in Excel)',
        'delibera' => 'Delibera di ammissione',
        'stato' => 'Stato',
        'cessazione' => 'Data e tipo di cessazione',
        'motivo_cessazione' => 'Motivo della cessazione',
    ];

    /** Nel PDF non c'è mai stato: toglierlo non ne fa un estratto. */
    private const SOLO_EXCEL = 'tipo_socio';

    /** @param  list<string>  $scelti */
    private function __construct(private readonly array $scelti) {}

    public static function tutti(): self
    {
        return new self(array_keys(self::CAMPI));
    }

    /** Per la copia archiviata: l'indirizzo si cancella dopo la cessazione, una copia che non cambia lo terrebbe per sempre (#384). */
    public static function perArchivio(): self
    {
        return new self(array_values(array_diff(array_keys(self::CAMPI), ['indirizzo'])));
    }

    /**
     * Senza scelta tutti i campi. Il modulo manda «scelta» perché le caselle
     * vuote non arrivano: chi le toglie tutte non deve ricevere il libro intero.
     */
    public static function daRichiesta(Request $request): self
    {
        if (! $request->has('scelta') && ! $request->has('campi')) {
            return self::tutti();
        }

        $chiesti = (array) $request->query('campi', []);

        return new self(array_values(array_filter(array_keys(self::CAMPI), fn (string $c) => in_array($c, $chiesti, true))));
    }

    public function ha(string $campo): bool
    {
        return in_array($campo, $this->scelti, true);
    }

    public function estratto(bool $pdf = false): bool
    {
        $mancanti = array_diff(array_keys(self::CAMPI), $this->scelti, $pdf ? [self::SOLO_EXCEL] : []);

        return $mancanti !== [];
    }

    /** Titolo del file: un libro con campi in meno non deve sembrare quello completo. */
    public function titolo(bool $pdf = false): string
    {
        return $this->estratto($pdf) ? 'Estratto del libro soci' : 'Libro soci';
    }

    /** Senza stato né cessazione gli ex soci sembrerebbero soci di oggi: il file lo dice. */
    public function avvisoCessati(): ?string
    {
        return $this->ha('stato') || $this->ha('cessazione') ? null : 'Può comprendere anche persone che non sono più socie.';
    }
}

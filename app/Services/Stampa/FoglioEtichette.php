<?php

namespace App\Services\Stampa;

use InvalidArgumentException;

/**
 * Formati di fogli di etichette adesive A4 (issue #65, riusabile da #47):
 * catalogo fisso con colonne, righe e misure in millimetri. Le posizioni
 * delle celle si calcolano dai margini e dal passo (etichetta + spaziatura).
 */
final class FoglioEtichette
{
    /**
     * @var array<string, array{nome: string, colonne: int, righe: int, larghezza: float, altezza: float, margine_sinistro: float, margine_superiore: float, spazio_orizzontale: float, spazio_verticale: float}>
     */
    private const FORMATI = [
        '3x8' => [
            'nome' => '24 etichette 70 × 37 mm (3 × 8)',
            'colonne' => 3, 'righe' => 8,
            'larghezza' => 70.0, 'altezza' => 37.0,
            'margine_sinistro' => 0.0, 'margine_superiore' => 0.5,
            'spazio_orizzontale' => 0.0, 'spazio_verticale' => 0.0,
        ],
        '3x7' => [
            'nome' => '21 etichette 70 × 42,3 mm (3 × 7)',
            'colonne' => 3, 'righe' => 7,
            'larghezza' => 70.0, 'altezza' => 42.3,
            'margine_sinistro' => 0.0, 'margine_superiore' => 0.4,
            'spazio_orizzontale' => 0.0, 'spazio_verticale' => 0.0,
        ],
        '2x7' => [
            'nome' => '14 etichette 99,1 × 38,1 mm (2 × 7)',
            'colonne' => 2, 'righe' => 7,
            'larghezza' => 99.1, 'altezza' => 38.1,
            'margine_sinistro' => 4.7, 'margine_superiore' => 15.15,
            'spazio_orizzontale' => 2.5, 'spazio_verticale' => 0.0,
        ],
        '2x4' => [
            'nome' => '8 etichette 99,1 × 67,7 mm (2 × 4)',
            'colonne' => 2, 'righe' => 4,
            'larghezza' => 99.1, 'altezza' => 67.7,
            'margine_sinistro' => 4.7, 'margine_superiore' => 13.1,
            'spazio_orizzontale' => 2.5, 'spazio_verticale' => 0.0,
        ],
    ];

    /**
     * @param  array{nome: string, colonne: int, righe: int, larghezza: float, altezza: float, margine_sinistro: float, margine_superiore: float, spazio_orizzontale: float, spazio_verticale: float}  $misure
     */
    private function __construct(private readonly array $misure) {}

    public static function formato(string $codice): self
    {
        if (! isset(self::FORMATI[$codice])) {
            throw new InvalidArgumentException("Formato di etichette sconosciuto: {$codice}");
        }

        return new self(self::FORMATI[$codice]);
    }

    /**
     * Codici dei formati disponibili, per la validazione.
     *
     * @return list<string>
     */
    public static function codici(): array
    {
        return array_keys(self::FORMATI);
    }

    /**
     * Formati per le select: codice => descrizione.
     *
     * @return array<string, string>
     */
    public static function elenco(): array
    {
        return array_map(fn (array $f) => $f['nome'], self::FORMATI);
    }

    public function perFoglio(): int
    {
        return $this->misure['colonne'] * $this->misure['righe'];
    }

    /**
     * Larghezza dell'etichetta in mm.
     *
     * @api usato dalla vista PDF delle etichette
     */
    public function larghezza(): float
    {
        return $this->misure['larghezza'];
    }

    /**
     * Altezza dell'etichetta in mm.
     *
     * @api usato dalla vista PDF delle etichette
     */
    public function altezza(): float
    {
        return $this->misure['altezza'];
    }

    /**
     * Posizione in mm dell'angolo in alto a sinistra della cella $indice
     * (0-based, per righe da sinistra a destra) nel foglio.
     *
     * @return array{x: float, y: float}
     */
    public function posizione(int $indice): array
    {
        $indice %= $this->perFoglio();
        $colonna = $indice % $this->misure['colonne'];
        $riga = intdiv($indice, $this->misure['colonne']);

        return [
            'x' => round($this->misure['margine_sinistro'] + $colonna * ($this->misure['larghezza'] + $this->misure['spazio_orizzontale']), 2),
            'y' => round($this->misure['margine_superiore'] + $riga * ($this->misure['altezza'] + $this->misure['spazio_verticale']), 2),
        ];
    }
}

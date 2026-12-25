<?php

namespace App\Services\Tessere\Disegno;

/**
 * Disposizioni di partenza dell'editor. Tutte hanno il QR: senza, la tessera
 * stampata non si legge allo scanner.
 *
 * @phpstan-import-type Elemento from DisegnoTessera
 * @phpstan-import-type Lato from DisegnoTessera
 */
final class DisposizioniTessera
{
    /** @return array<string, array{nome: string, descrizione: string, fronte: Lato}> */
    public static function tutte(): array
    {
        return [
            'classica' => [
                'nome' => 'Classica',
                'descrizione' => 'Come la tessera di sempre: logo, foto, dati e QR.',
                'fronte' => self::lato('#ffffff', [
                    self::riquadro('logo', 3, 2.5, 9, 7),
                    self::campo('associazione', 13, 4.2, 47, 7.5, '#003366', grassetto: true),
                    self::campo('anno', 61, 4.6, 21.6, 6, '#555555', prefisso: 'Tessera', allinea: 'right'),
                    self::forma(3, 10.4, 79.6, 0.4, '#003366'),
                    self::riquadro('foto', 3, 13.5, 24, 30),
                    self::campo('nome', 30, 13, 52.6, 10, '#222222', grassetto: true),
                    self::campo('cognome', 30, 18, 52.6, 10, '#222222', grassetto: true),
                    self::campo('numero_socio', 30, 27, 32, 7, '#222222', prefisso: 'N. socio'),
                    self::campo('numero_tessera', 30, 32, 32, 7, '#222222', prefisso: 'N. tessera'),
                    self::campo('data_scadenza', 30, 37, 32, 7, '#aa0000', grassetto: true, prefisso: 'Valida fino al'),
                    self::qr(63.6, 25.5, 19),
                ]),
            ],
            'grafica' => [
                'nome' => 'La tua grafica',
                'descrizione' => 'Immagine a tutta superficie con anno, numero socio, nome e cognome.',
                'fronte' => self::lato('#e8eef5', [
                    self::campo('anno', 6, 22, 40, 11, '#1f2937', grassetto: true),
                    self::campo('numero_socio', 6, 28.5, 40, 9, '#1f2937'),
                    self::campo('nome', 6, 34.5, 54, 11, '#1f2937', grassetto: true),
                    self::campo('cognome', 6, 40.5, 54, 11, '#1f2937', grassetto: true),
                    self::qr(63.6, 32, 18),
                ]),
            ],
            'foto' => [
                'nome' => 'Foto in evidenza',
                'descrizione' => 'Fascia colorata con il nome dell\'associazione e foto grande.',
                'fronte' => self::lato('#ffffff', [
                    self::forma(-2, -2, 90, 14, '#0f766e'),
                    self::campo('associazione', 4, 4, 62, 10, '#ffffff', grassetto: true),
                    self::campo('anno', 67, 4, 14.6, 10, '#ffffff', allinea: 'right'),
                    self::riquadro('foto', 4, 16, 24, 30),
                    self::campo('nome', 31, 16, 50.6, 11, '#111827', grassetto: true),
                    self::campo('cognome', 31, 21.5, 50.6, 11, '#111827', grassetto: true),
                    self::campo('tipo_socio', 31, 28.5, 30, 7, '#0f766e'),
                    self::campo('numero_tessera', 31, 36, 30, 7, '#374151', prefisso: 'N.'),
                    self::campo('data_scadenza', 31, 41, 30, 7, '#374151', prefisso: 'Scade il'),
                    self::qr(63.6, 32, 18),
                ]),
            ],
            'essenziale' => [
                'nome' => 'Essenziale',
                'descrizione' => 'Fondo scuro, nome grande e pochi dati.',
                'fronte' => self::lato('#1f2937', [
                    self::campo('associazione', 5, 5, 50, 8, '#cbd5e1'),
                    self::forma(5, 10.5, 12, 0.8, '#2dd4bf'),
                    self::campo('nome_completo', 5, 20, 75.6, 15, '#ffffff', grassetto: true),
                    self::campo('numero_tessera', 5, 37.5, 50, 8, '#cbd5e1', prefisso: 'Tessera'),
                    self::campo('data_scadenza', 5, 42.5, 50, 8, '#cbd5e1', prefisso: 'Valida fino al'),
                    self::qr(63.6, 32, 18),
                ]),
            ],
        ];
    }

    /**
     * @param  list<Elemento>  $elementi
     * @return Lato
     */
    private static function lato(string $colore, array $elementi): array
    {
        return ['colore' => $colore, 'immagine' => null, 'elementi' => $elementi];
    }

    /** @return Elemento */
    private static function campo(string $campo, float $x, float $y, float $w, float $punti, string $colore, bool $grassetto = false, string $prefisso = '', string $allinea = 'left'): array
    {
        return ['tipo' => 'campo', 'campo' => $campo, 'x' => $x, 'y' => $y, 'w' => $w, 'dimensione' => $punti, 'colore' => $colore, 'grassetto' => $grassetto, 'prefisso' => $prefisso, 'allinea' => $allinea, 'bloccato' => false];
    }

    /** @return Elemento */
    private static function riquadro(string $tipo, float $x, float $y, float $w, float $h): array
    {
        return ['tipo' => $tipo, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'bloccato' => false];
    }

    /** @return Elemento */
    private static function forma(float $x, float $y, float $w, float $h, string $colore): array
    {
        return self::riquadro('forma', $x, $y, $w, $h) + ['colore' => $colore];
    }

    /** @return Elemento */
    private static function qr(float $x, float $y, float $lato): array
    {
        return ['tipo' => 'qr', 'x' => $x, 'y' => $y, 'w' => $lato, 'bloccato' => false];
    }
}

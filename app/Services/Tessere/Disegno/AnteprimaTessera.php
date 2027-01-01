<?php

namespace App\Services\Tessere\Disegno;

use App\Models\Associazione;
use App\Models\TesseraTemplate;
use App\Services\Tessere\AnnoSociale;
use App\Services\Tessere\FormatoStampaTessera;
use App\Services\Tessere\TesseraPdfRenderer;
use App\Services\Tessere\TesseraQrService;
use App\Support\OraItaliana;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tessera di prova con dati inventati, per l'editor e per l'anteprima in PDF.
 * Il PDF passa dalle stesse viste della stampa vera.
 *
 * @phpstan-import-type Disegno from DisegnoTessera
 */
class AnteprimaTessera
{
    /** Id che non esiste: il QR di prova non verifica nessuno. */
    private const TESSERA_DI_PROVA = '00000000-0000-4000-8000-000000000000';

    public function __construct(
        private readonly TesseraPdfRenderer $renderer,
        private readonly ImpaginaTessera $impagina,
        private readonly SfondoTessera $sfondo,
        private readonly TesseraQrService $qr,
    ) {}

    /** @return array<string, array{etichetta: string, foto: bool, valori: array<string, string>}> */
    public function esempi(Associazione $associazione): array
    {
        $annoSociale = AnnoSociale::per($associazione);
        $anno = $annoSociale->corrente();
        $comuni = [
            'anno' => $annoSociale->etichetta($anno),
            'data_scadenza' => $annoSociale->fine($anno)->format('d/m/Y'),
            'data_emissione' => OraItaliana::oggi()->format('d/m/Y'),
            'associazione' => (string) $associazione->nome,
        ];
        $persona = fn (string $nome, string $cognome, string $numero, string $tipo, string $categoria): array => [
            'nome_completo' => trim($nome.' '.$cognome), 'nome' => $nome, 'cognome' => $cognome,
            'numero_socio' => $numero, 'numero_socio_breve' => DisegnoTessera::numeroBreve($numero), 'numero_tessera' => $anno.'0'.$numero,
            'tipo_socio' => $tipo, 'categoria' => $categoria,
        ] + $comuni;

        return [
            'normale' => ['etichetta' => 'Nome normale', 'foto' => true, 'valori' => $persona('Anna', 'Rossi', '042', 'Ordinario', 'Volontari')],
            'lungo' => ['etichetta' => 'Nome molto lungo', 'foto' => true, 'valori' => $persona('Maria Antonietta Elisabetta', 'Della Rovere Montefeltro di Casalbuttano', '100042', 'Sostenitore straordinario', 'Volontari della protezione civile')],
            'minimo' => ['etichetta' => 'Senza foto, tipo e categoria', 'foto' => false, 'valori' => $persona('Ugo', 'Re', '7', '', '')],
        ];
    }

    public function qr(): string
    {
        return $this->qr->generateDataUri($this->qr->verificationUrl(self::TESSERA_DI_PROVA), 4);
    }

    /** @param  Disegno  $disegno */
    public function pdf(Associazione $associazione, TesseraTemplate $template, array $disegno, string $esempio, FormatoStampaTessera $formato): Response
    {
        $dati = $this->esempi($associazione)[$esempio];
        $pagina = ['disegno' => $this->impagina->impagina($disegno, $this->sfondo->file($template), [
            'valori' => $dati['valori'],
            'qr' => $this->qr(),
            'logo' => $this->renderer->logoPercorso($associazione),
            'foto' => null,
            'segnaposto' => $dati['foto'],
        ], ...$formato->misureCard())];
        $copie = $formato->layout()['card_per_pagina'] ?? 1;

        return $this->renderer->pdfCard($associazione, collect(array_fill(0, $copie, $pagina)), $formato, 'anteprima-tessera.pdf');
    }
}

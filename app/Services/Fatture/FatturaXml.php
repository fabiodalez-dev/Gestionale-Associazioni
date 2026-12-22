<?php

namespace App\Services\Fatture;

use App\Models\Associazione;
use App\Models\ContattoEsterno;
use App\Models\FatturaEmessa;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * File XML della fattura elettronica ordinaria (specifiche tecniche 1.10
 * dell'Agenzia delle entrate, formati FPR12 e FPA12), validato con lo schema
 * ufficiale prima di uscire. La trasmissione al Sistema di interscambio resta
 * fuori: il file si carica dal portale "Fatture e corrispettivi".
 */
class FatturaXml
{
    private const NAMESPACE = 'http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2';

    private DOMDocument $documento;

    /**
     * Dati che mancano per emettere, in parole per chi compila.
     *
     * @return list<string>
     */
    public function mancanti(Associazione $associazione, ?ContattoEsterno $cliente): array
    {
        $manca = [];
        if (preg_match('/^\d{11}$/', self::partitaIva($associazione->partita_iva)) !== 1) {
            $manca[] = "Partita IVA dell'associazione (11 cifre).";
        }
        if (preg_match('/^(\d{11}|[A-Z0-9]{16})$/', self::codiceFiscale($associazione)) !== 1) {
            $manca[] = "Codice fiscale dell'associazione (11 cifre).";
        }
        foreach (['indirizzo' => 'Indirizzo', 'citta' => 'Città'] as $campo => $nome) {
            if (blank($associazione->{$campo})) {
                $manca[] = $nome." dell'associazione.";
            }
        }
        if (preg_match('/^\d{5}$/', (string) $associazione->cap) !== 1) {
            $manca[] = "CAP dell'associazione (5 cifre).";
        }

        if ($cliente === null) {
            return [...$manca, 'Cliente.'];
        }

        if ($cliente->nazione !== 'IT' && blank($cliente->partita_iva)) {
            $manca[] = 'Partita IVA del cliente estero (o il suo identificativo fiscale, nello stesso campo).';
        } elseif (blank($cliente->partita_iva) && blank($cliente->codice_fiscale)) {
            $manca[] = 'Partita IVA o codice fiscale del cliente.';
        }
        foreach (['indirizzo' => 'Indirizzo', 'comune' => 'Comune'] as $campo => $nome) {
            if (blank($cliente->{$campo})) {
                $manca[] = $nome.' del cliente.';
            }
        }
        if ($cliente->nazione === 'IT' && preg_match('/^\d{5}$/', (string) $cliente->cap) !== 1) {
            $manca[] = 'CAP del cliente (5 cifre).';
        }

        return $manca;
    }

    public static function nomeFile(Associazione $associazione, FatturaEmessa $fattura): string
    {
        return 'IT'.self::codiceFiscale($associazione).'_'.self::progressivo((int) $fattura->progressivo_invio).'.xml';
    }

    /**
     * XML della fattura già numerata. I dati del cliente sono quelli copiati
     * sulla fattura all'emissione.
     */
    public function genera(FatturaEmessa $fattura, Associazione $associazione): string
    {
        /** @var array<string, string|null> $cliente */
        $cliente = $fattura->cliente ?? [];
        $codice = strtoupper((string) ($cliente['codice_destinatario'] ?? ''));
        $estero = ($cliente['nazione'] ?? 'IT') !== 'IT';
        // Sei caratteri: ufficio pubblico (IPA). Sette zeri: cliente senza codice
        $pubblica = strlen($codice) === 6;
        if ($codice === '') {
            $codice = $estero ? 'XXXXXXX' : '0000000';
        }

        $this->documento = new DOMDocument('1.0', 'UTF-8');
        $this->documento->formatOutput = true;
        $radice = $this->documento->createElementNS(self::NAMESPACE, 'p:FatturaElettronica');
        $radice->setAttribute('versione', $pubblica ? 'FPA12' : 'FPR12');
        $this->documento->appendChild($radice);

        $testata = $this->figlio($radice, 'FatturaElettronicaHeader');
        $iva = self::partitaIva($associazione->partita_iva);

        $trasmissione = $this->figlio($testata, 'DatiTrasmissione');
        // Per i soggetti italiani è il codice fiscale, non la partita IVA: altrimenti scarto 00300
        $this->idFiscale($trasmissione, 'IdTrasmittente', 'IT', self::codiceFiscale($associazione));
        $this->campo($trasmissione, 'ProgressivoInvio', self::progressivo((int) $fattura->progressivo_invio));
        $this->campo($trasmissione, 'FormatoTrasmissione', $pubblica ? 'FPA12' : 'FPR12');
        $this->campo($trasmissione, 'CodiceDestinatario', $codice);
        if ($codice === '0000000' && filled($cliente['pec'] ?? null)) {
            $this->campo($trasmissione, 'PECDestinatario', $cliente['pec']);
        }

        $cedente = $this->figlio($testata, 'CedentePrestatore');
        $anagrafica = $this->figlio($cedente, 'DatiAnagrafici');
        $this->idFiscale($anagrafica, 'IdFiscaleIVA', 'IT', $iva);
        if (filled($associazione->codice_fiscale)) {
            $this->campo($anagrafica, 'CodiceFiscale', self::codiceFiscale($associazione));
        }
        $this->campo($this->figlio($anagrafica, 'Anagrafica'), 'Denominazione', $associazione->nome, 80);
        $this->campo($anagrafica, 'RegimeFiscale', $associazione->fatturazione()->regime_fiscale);
        $this->sede($cedente, $associazione->indirizzo, $associazione->cap, $associazione->citta, $associazione->provincia, 'IT');

        $committente = $this->figlio($testata, 'CessionarioCommittente');
        $anagrafica = $this->figlio($committente, 'DatiAnagrafici');
        if (filled($cliente['partita_iva'] ?? null)) {
            $nazione = (string) ($cliente['nazione'] ?? 'IT');
            $this->idFiscale($anagrafica, 'IdFiscaleIVA', $nazione, self::partitaIva($cliente['partita_iva'], $nazione));
        }
        if (filled($cliente['codice_fiscale'] ?? null) && ! $estero) {
            $this->campo($anagrafica, 'CodiceFiscale', strtoupper(trim((string) $cliente['codice_fiscale'])));
        }
        $this->campo($this->figlio($anagrafica, 'Anagrafica'), 'Denominazione', $cliente['nome'] ?? '', 80);
        $this->sede($committente, $cliente['indirizzo'] ?? '', $estero ? '00000' : ($cliente['cap'] ?? ''), $cliente['comune'] ?? '', $estero ? null : ($cliente['provincia'] ?? null), (string) ($cliente['nazione'] ?? 'IT'));

        $this->corpo($radice, $fattura, $associazione);

        $xml = (string) $this->documento->saveXML();
        self::verifica($xml);

        return $xml;
    }

    /**
     * Valida il file con lo schema ufficiale.
     */
    public static function verifica(string $xml): void
    {
        $precedente = libxml_use_internal_errors(true);
        try {
            $documento = new DOMDocument;
            $documento->loadXML($xml, LIBXML_NONET);
            if (! $documento->schemaValidate(resource_path('fatturapa/fattura-ordinaria-1.2.4.xsd'))) {
                $errori = array_map(fn (\LibXMLError $e) => trim($e->message), libxml_get_errors());

                throw new RuntimeException(implode(' ', array_slice(array_unique($errori), 0, 5)));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($precedente);
        }
    }

    private function corpo(DOMElement $radice, FatturaEmessa $fattura, Associazione $associazione): void
    {
        $corpo = $this->figlio($radice, 'FatturaElettronicaBody');
        $generali = $this->figlio($corpo, 'DatiGenerali');
        $dati = $this->figlio($generali, 'DatiGeneraliDocumento');
        $this->campo($dati, 'TipoDocumento', $fattura->tipo);
        $this->campo($dati, 'Divisa', 'EUR');
        $this->campo($dati, 'Data', $fattura->data->toDateString());
        $this->campo($dati, 'Numero', $fattura->numeroCompleto());
        if ($fattura->bollo) {
            $bollo = $this->figlio($dati, 'DatiBollo');
            $this->campo($bollo, 'BolloVirtuale', 'SI');
            $this->campo($bollo, 'ImportoBollo', '2.00');
        }
        $this->campo($dati, 'ImportoTotaleDocumento', $fattura->totale);
        if (filled($fattura->causale)) {
            $this->campo($dati, 'Causale', $fattura->causale, 200);
        }

        $collegata = $fattura->fatturaCollegata;
        if ($collegata !== null) {
            $riferimento = $this->figlio($generali, 'DatiFattureCollegate');
            $this->campo($riferimento, 'IdDocumento', $collegata->numeroCompleto());
            $this->campo($riferimento, 'Data', $collegata->data->toDateString());
        }

        $beni = $this->figlio($corpo, 'DatiBeniServizi');
        $aliquota = number_format((float) $fattura->aliquota_iva, 2, '.', '');
        foreach ($fattura->righe as $i => $riga) {
            $linea = $this->figlio($beni, 'DettaglioLinee');
            $this->campo($linea, 'NumeroLinea', (string) ($i + 1));
            $this->campo($linea, 'Descrizione', $riga['descrizione'], 1000);
            $this->campo($linea, 'Quantita', number_format((float) $riga['quantita'], 2, '.', ''));
            $this->campo($linea, 'PrezzoUnitario', number_format((float) $riga['prezzo'], 2, '.', ''));
            $this->campo($linea, 'PrezzoTotale', number_format((float) $riga['totale'], 2, '.', ''));
            $this->campo($linea, 'AliquotaIVA', $aliquota);
            if (filled($fattura->natura_iva)) {
                $this->campo($linea, 'Natura', $fattura->natura_iva);
            }
        }

        $riepilogo = $this->figlio($beni, 'DatiRiepilogo');
        $this->campo($riepilogo, 'AliquotaIVA', $aliquota);
        if (filled($fattura->natura_iva)) {
            $this->campo($riepilogo, 'Natura', $fattura->natura_iva);
        }
        $this->campo($riepilogo, 'ImponibileImporto', $fattura->imponibile);
        $this->campo($riepilogo, 'Imposta', $fattura->imposta);
        if (blank($fattura->natura_iva)) {
            $this->campo($riepilogo, 'EsigibilitaIVA', $fattura->esigibilita);
        }
        if (filled($fattura->riferimento_normativo)) {
            $this->campo($riepilogo, 'RiferimentoNormativo', $fattura->riferimento_normativo, 100);
        }

        $iban = $associazione->fatturazione()->iban;
        if ($iban !== '' && $fattura->tipo === FatturaEmessa::TIPO_FATTURA) {
            $pagamento = $this->figlio($corpo, 'DatiPagamento');
            $this->campo($pagamento, 'CondizioniPagamento', 'TP02');
            $dettaglio = $this->figlio($pagamento, 'DettaglioPagamento');
            $this->campo($dettaglio, 'ModalitaPagamento', 'MP05');
            if ($fattura->scadenza !== null) {
                $this->campo($dettaglio, 'DataScadenzaPagamento', $fattura->scadenza->toDateString());
            }
            $this->campo($dettaglio, 'ImportoPagamento', number_format($fattura->importoDovuto(), 2, '.', ''));
            $this->campo($dettaglio, 'IBAN', $iban);
        }
    }

    private function sede(DOMElement $padre, ?string $indirizzo, ?string $cap, ?string $comune, ?string $provincia, string $nazione): void
    {
        $sede = $this->figlio($padre, 'Sede');
        $this->campo($sede, 'Indirizzo', $indirizzo, 60);
        $this->campo($sede, 'CAP', $cap);
        $this->campo($sede, 'Comune', $comune, 60);
        if (preg_match('/^[A-Za-z]{2}$/', (string) $provincia) === 1) {
            $this->campo($sede, 'Provincia', strtoupper((string) $provincia));
        }
        $this->campo($sede, 'Nazione', $nazione);
    }

    private function idFiscale(DOMElement $padre, string $nome, string $paese, string $codice): void
    {
        $id = $this->figlio($padre, $nome);
        $this->campo($id, 'IdPaese', $paese);
        $this->campo($id, 'IdCodice', $codice);
    }

    private function figlio(DOMElement $padre, string $nome): DOMElement
    {
        $figlio = $this->documento->createElement($nome);
        $padre->appendChild($figlio);

        return $figlio;
    }

    private function campo(DOMElement $padre, string $nome, ?string $valore, ?int $massimo = null): void
    {
        $testo = self::latino((string) $valore);
        $this->figlio($padre, $nome)->appendChild(
            $this->documento->createTextNode($massimo !== null ? mb_substr($testo, 0, $massimo) : $testo),
        );
    }

    /**
     * Le specifiche ammettono solo i caratteri latini di base: virgolette e
     * trattini tipografici diventano semplici, il resto si traslittera.
     */
    private static function latino(string $testo): string
    {
        $testo = strtr($testo, ['’' => "'", '‘' => "'", '“' => '"', '”' => '"', '–' => '-', '—' => '-', '…' => '...', '€' => 'EUR']);
        $testo = (string) preg_replace_callback(
            '/[^\x{20}-\x{7E}\x{A0}-\x{FF}\n]/u',
            fn (array $m) => Str::ascii($m[0]) ?: ' ',
            $testo,
        );

        return trim((string) preg_replace('/\s+/u', ' ', $testo));
    }

    private static function partitaIva(?string $valore, string $nazione = 'IT'): string
    {
        $valore = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $valore));

        return str_starts_with($valore, $nazione) ? substr($valore, 2) : $valore;
    }

    private static function codiceFiscale(Associazione $associazione): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', (string) $associazione->codice_fiscale));
    }

    /** Il progressivo come appare nel nome del file: cinque caratteri in base 36. */
    public static function progressivo(int $numero): string
    {
        return str_pad(strtoupper(base_convert((string) $numero, 10, 36)), 5, '0', STR_PAD_LEFT);
    }
}

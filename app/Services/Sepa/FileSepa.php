<?php

namespace App\Services\Sepa;

use App\Models\AddebitoSepa;
use App\Models\Associazione;
use App\Models\DistintaSepa;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Str;

/**
 * File ISO 20022 pain.008 con gli addebiti di una distinta, schema SEPA Core.
 * La sequenza è sempre RCUR: dal 2016 le regole SEPA non chiedono più FRST
 * per il primo addebito.
 */
class FileSepa
{
    private DOMDocument $documento;

    public function genera(DistintaSepa $distinta, Associazione $associazione): string
    {
        $impostazioni = $associazione->sepa();
        $iban = $associazione->fatturazione()->iban;
        $addebiti = $distinta->addebiti()->with('mandato')->orderBy('id')->get();
        $numero = (string) $addebiti->count();
        $totale = number_format((float) $distinta->totale, 2, '.', '');
        $nome = self::testo($associazione->nome, 70);

        $this->documento = new DOMDocument('1.0', 'UTF-8');
        $this->documento->formatOutput = true;
        $radice = $this->documento->createElementNS('urn:iso:std:iso:20022:tech:xsd:'.$impostazioni->versione, 'Document');
        $this->documento->appendChild($radice);
        $corpo = $this->nodo($radice, 'CstmrDrctDbtInitn');

        $testa = $this->nodo($corpo, 'GrpHdr');
        $this->nodo($testa, 'MsgId', $distinta->messaggio);
        $this->nodo($testa, 'CreDtTm', ($distinta->created_at ?? now())->format('Y-m-d\TH:i:s'));
        $this->nodo($testa, 'NbOfTxs', $numero);
        $this->nodo($testa, 'CtrlSum', $totale);
        $this->nodo($this->nodo($testa, 'InitgPty'), 'Nm', $nome);

        $lotto = $this->nodo($corpo, 'PmtInf');
        $this->nodo($lotto, 'PmtInfId', $distinta->messaggio.'-1');
        $this->nodo($lotto, 'PmtMtd', 'DD');
        $this->nodo($lotto, 'NbOfTxs', $numero);
        $this->nodo($lotto, 'CtrlSum', $totale);
        $tipo = $this->nodo($lotto, 'PmtTpInf');
        $this->nodo($this->nodo($tipo, 'SvcLvl'), 'Cd', 'SEPA');
        $this->nodo($this->nodo($tipo, 'LclInstrm'), 'Cd', 'CORE');
        $this->nodo($tipo, 'SeqTp', 'RCUR');
        $this->nodo($lotto, 'ReqdColltnDt', $distinta->addebito_il->toDateString());
        $this->nodo($this->nodo($lotto, 'Cdtr'), 'Nm', $nome);
        $this->nodo($this->nodo($this->nodo($lotto, 'CdtrAcct'), 'Id'), 'IBAN', $iban);
        $this->banca($lotto, 'CdtrAgt');
        $this->nodo($lotto, 'ChrgBr', 'SLEV');
        $schema = $this->nodo($this->nodo($this->nodo($this->nodo($lotto, 'CdtrSchmeId'), 'Id'), 'PrvtId'), 'Othr');
        $this->nodo($schema, 'Id', $impostazioni->creditore);
        $this->nodo($this->nodo($schema, 'SchmeNm'), 'Prtry', 'SEPA');

        foreach ($addebiti as $addebito) {
            $this->addebito($lotto, $addebito);
        }

        return (string) $this->documento->saveXML();
    }

    private function addebito(DOMElement $lotto, AddebitoSepa $addebito): void
    {
        $mandato = $addebito->mandato;
        if ($mandato === null) {
            return;
        }
        $riga = $this->nodo($lotto, 'DrctDbtTxInf');
        // 35 caratteri al massimo: l'UUID senza trattini
        $this->nodo($this->nodo($riga, 'PmtId'), 'EndToEndId', str_replace('-', '', $addebito->id));
        $this->nodo($riga, 'InstdAmt', number_format((float) $addebito->importo, 2, '.', ''))->setAttribute('Ccy', 'EUR');
        $riferimento = $this->nodo($this->nodo($riga, 'DrctDbtTx'), 'MndtRltdInf');
        $this->nodo($riferimento, 'MndtId', $mandato->riferimento);
        $this->nodo($riferimento, 'DtOfSgntr', $mandato->firmato_il->toDateString());
        $this->banca($riga, 'DbtrAgt');
        $this->nodo($this->nodo($riga, 'Dbtr'), 'Nm', self::testo($mandato->intestatario, 70));
        $this->nodo($this->nodo($this->nodo($riga, 'DbtrAcct'), 'Id'), 'IBAN', $mandato->iban);
        $this->nodo($this->nodo($riga, 'RmtInf'), 'Ustrd', self::testo($addebito->descrizione, 140));
    }

    /** Con il solo IBAN la banca si indica come "NOTPROVIDED". */
    private function banca(DOMElement $padre, string $nome): void
    {
        $this->nodo($this->nodo($this->nodo($this->nodo($padre, $nome), 'FinInstnId'), 'Othr'), 'Id', 'NOTPROVIDED');
    }

    private function nodo(DOMElement $padre, string $nome, ?string $valore = null): DOMElement
    {
        $nodo = $this->documento->createElementNS((string) $padre->namespaceURI, $nome);
        if ($valore !== null) {
            $nodo->appendChild($this->documento->createTextNode($valore));
        }
        $padre->appendChild($nodo);

        return $nodo;
    }

    /** Solo i caratteri ammessi dallo schema SEPA. */
    public static function testo(?string $testo, int $massimo): string
    {
        $pulito = (string) preg_replace("/[^A-Za-z0-9\/\-?:().,'+ ]/", ' ', Str::ascii((string) $testo));

        return trim(mb_substr(trim((string) preg_replace('/\s+/', ' ', $pulito)), 0, $massimo));
    }
}

<?php

namespace App\Services\Sepa;

use App\Models\Associazione;
use App\Models\Bonifico;
use App\Models\DistintaBonifici;
use DOMDocument;
use DOMElement;

/** File ISO 20022 pain.001 con i bonifici di una distinta, schema SEPA Credit Transfer. */
class FileBonificiSepa
{
    use ScriveIso20022;

    public function genera(DistintaBonifici $distinta, Associazione $associazione): string
    {
        $versione = $associazione->sepa()->versione_bonifici;
        $bonifici = $distinta->bonifici()->where('esito', '!=', Bonifico::ESITO_RESPINTO)->orderBy('id')->get();
        $numero = (string) $bonifici->count();
        $totale = number_format($distinta->load('bonifici')->addebitato(), 2, '.', '');
        $nome = FileSepa::testo($associazione->nome, 70);

        $this->documento = new DOMDocument('1.0', 'UTF-8');
        $this->documento->formatOutput = true;
        $radice = $this->documento->createElementNS('urn:iso:std:iso:20022:tech:xsd:'.$versione, 'Document');
        $this->documento->appendChild($radice);
        $corpo = $this->nodo($radice, 'CstmrCdtTrfInitn');

        $testa = $this->nodo($corpo, 'GrpHdr');
        $this->nodo($testa, 'MsgId', $distinta->messaggio);
        $this->nodo($testa, 'CreDtTm', ($distinta->created_at ?? now())->format('Y-m-d\TH:i:s'));
        $this->nodo($testa, 'NbOfTxs', $numero);
        $this->nodo($testa, 'CtrlSum', $totale);
        $this->nodo($this->nodo($testa, 'InitgPty'), 'Nm', $nome);

        $lotto = $this->nodo($corpo, 'PmtInf');
        $this->nodo($lotto, 'PmtInfId', $distinta->messaggio.'-1');
        $this->nodo($lotto, 'PmtMtd', 'TRF');
        $this->nodo($lotto, 'NbOfTxs', $numero);
        $this->nodo($lotto, 'CtrlSum', $totale);
        $this->nodo($this->nodo($this->nodo($lotto, 'PmtTpInf'), 'SvcLvl'), 'Cd', 'SEPA');
        $data = $distinta->esecuzione_il->toDateString();
        // Dalla versione 9 la data è una scelta fra giorno e giorno con ora
        $versione === 'pain.001.001.03'
            ? $this->nodo($lotto, 'ReqdExctnDt', $data)
            : $this->nodo($this->nodo($lotto, 'ReqdExctnDt'), 'Dt', $data);
        $this->nodo($this->nodo($lotto, 'Dbtr'), 'Nm', $nome);
        $this->nodo($this->nodo($this->nodo($lotto, 'DbtrAcct'), 'Id'), 'IBAN', $distinta->iban);
        $this->banca($lotto, 'DbtrAgt');
        $this->nodo($lotto, 'ChrgBr', 'SLEV');

        foreach ($bonifici as $bonifico) {
            $this->bonifico($lotto, $bonifico);
        }

        return (string) $this->documento->saveXML();
    }

    private function bonifico(DOMElement $lotto, Bonifico $bonifico): void
    {
        $riga = $this->nodo($lotto, 'CdtTrfTxInf');
        $this->nodo($this->nodo($riga, 'PmtId'), 'EndToEndId', $bonifico->riferimento());
        $this->nodo($this->nodo($riga, 'Amt'), 'InstdAmt', number_format((float) $bonifico->importo, 2, '.', ''))->setAttribute('Ccy', 'EUR');
        $this->nodo($this->nodo($riga, 'Cdtr'), 'Nm', FileSepa::testo($bonifico->beneficiario, 70));
        $this->nodo($this->nodo($this->nodo($riga, 'CdtrAcct'), 'Id'), 'IBAN', (string) $bonifico->iban);
        $this->nodo($this->nodo($riga, 'RmtInf'), 'Ustrd', FileSepa::testo($bonifico->causale, 140));
    }
}

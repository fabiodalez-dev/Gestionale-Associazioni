<?php

namespace App\Services\Sepa;

use DOMDocument;
use DOMElement;

/** Nodi dei file ISO 20022 per la banca. */
trait ScriveIso20022
{
    private DOMDocument $documento;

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
}

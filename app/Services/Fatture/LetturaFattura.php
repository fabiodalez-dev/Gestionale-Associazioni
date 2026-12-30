<?php

namespace App\Services\Fatture;

use App\Models\FatturaRicevuta;
use App\Rules\Iban;
use DOMDocument;
use DOMXPath;
use InvalidArgumentException;

/**
 * Legge le fatture dei fornitori dal file scaricato dal portale "Fatture e
 * corrispettivi": XML semplice o firmato (.p7m). Un file può contenere più
 * fatture dello stesso fornitore.
 */
class LetturaFattura
{
    /**
     * @return array{committente: list<string>, fornitore: array{nome: string, partita_iva: string|null, codice_fiscale: string|null, indirizzo: string|null, cap: string|null, comune: string|null, provincia: string|null, nazione: string}, fatture: list<array{tipo: string, numero: string, data: string, scadenza: string|null, descrizione: string|null, aliquota_iva: string|null, imposta: string, totale: string, ritenuta: string, iban: string|null, modalita_pagamento: string|null, pagamento_diverso: bool}>}
     */
    public function leggi(string $contenuto): array
    {
        // Un XML comincia con "<" (dopo l'eventuale BOM); in un .p7m il "<" c'è, ma più avanti
        $firmato = ! str_starts_with(ltrim((string) preg_replace('/^\xEF\xBB\xBF/', '', $contenuto)), '<');
        $xpath = $this->apri($firmato ? $this->togliFirma($contenuto) : $contenuto);
        $testo = function (string $percorso, ?\DOMNode $nodo = null) use ($xpath): ?string {
            $valore = trim((string) $xpath->evaluate('string('.$percorso.')', $nodo));

            return $valore !== '' ? $valore : null;
        };
        $limita = fn (?string $valore, int $massimo) => $valore !== null ? mb_substr($valore, 0, $massimo) : null;

        $cedente = '/*/FatturaElettronicaHeader/CedentePrestatore';
        $nome = $testo("$cedente/DatiAnagrafici/Anagrafica/Denominazione")
            ?? trim($testo("$cedente/DatiAnagrafici/Anagrafica/Nome").' '.$testo("$cedente/DatiAnagrafici/Anagrafica/Cognome"));
        $committente = '/*/FatturaElettronicaHeader/CessionarioCommittente/DatiAnagrafici';

        $fatture = [];
        foreach ($xpath->query('/*/FatturaElettronicaBody') ?: [] as $corpo) {
            $numero = $testo('DatiGenerali/DatiGeneraliDocumento/Numero', $corpo);
            $data = $testo('DatiGenerali/DatiGeneraliDocumento/Data', $corpo);
            if ($numero === null || $data === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) !== 1) {
                throw new InvalidArgumentException('Nel file mancano numero o data della fattura.');
            }

            $imponibile = 0.0;
            $imposta = 0.0;
            $aliquote = [];
            foreach ($xpath->query('DatiBeniServizi/DatiRiepilogo', $corpo) ?: [] as $riepilogo) {
                $imponibile += (float) $testo('ImponibileImporto', $riepilogo) + (float) $testo('Arrotondamento', $riepilogo);
                $imposta += (float) $testo('Imposta', $riepilogo);
                $aliquote[] = (float) $testo('AliquotaIVA', $riepilogo);
            }
            $totale = $testo('DatiGenerali/DatiGeneraliDocumento/ImportoTotaleDocumento', $corpo);
            // Possono essere più d'una (acconto IRPEF, contributi)
            $ritenuta = 0.0;
            foreach ($xpath->query('DatiGenerali/DatiGeneraliDocumento/DatiRitenuta', $corpo) ?: [] as $nodo) {
                $ritenuta += (float) $testo('ImportoRitenuta', $nodo);
            }
            $scadenza = $testo('DatiPagamento/DettaglioPagamento/DataScadenzaPagamento', $corpo);

            $lordo = abs($totale !== null ? (float) $totale : $imponibile + $imposta);

            $fatture[] = [
                'tipo' => (string) ($testo('DatiGenerali/DatiGeneraliDocumento/TipoDocumento', $corpo) ?? 'TD01'),
                'numero' => mb_substr($numero, 0, 50),
                'data' => $data,
                'scadenza' => $scadenza !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $scadenza) === 1 ? $scadenza : null,
                'descrizione' => $limita($testo('DatiGenerali/DatiGeneraliDocumento/Causale', $corpo) ?? $testo('DatiBeniServizi/DettaglioLinee/Descrizione', $corpo), 255),
                'aliquota_iva' => count(array_unique($aliquote)) === 1 ? number_format($aliquote[0], 2, '.', '') : null,
                'imposta' => number_format(abs($imposta), 2, '.', ''),
                'totale' => number_format($lordo, 2, '.', ''),
                'ritenuta' => number_format(abs($ritenuta), 2, '.', ''),
            ] + $this->pagamento($xpath, $corpo, $lordo - abs($ritenuta));
        }

        if ($nome === '' || $fatture === []) {
            throw new InvalidArgumentException('Il file non è una fattura elettronica ordinaria.');
        }

        return [
            'committente' => array_values(array_filter([
                $testo("$committente/IdFiscaleIVA/IdCodice"),
                $testo("$committente/CodiceFiscale"),
            ])),
            'fornitore' => [
                'nome' => mb_substr($nome, 0, 200),
                'partita_iva' => $limita($testo("$cedente/DatiAnagrafici/IdFiscaleIVA/IdCodice"), 28),
                'codice_fiscale' => $limita($testo("$cedente/DatiAnagrafici/CodiceFiscale"), 16),
                'indirizzo' => $limita($testo("$cedente/Sede/Indirizzo"), 60),
                'cap' => $limita($testo("$cedente/Sede/CAP"), 5),
                'comune' => $limita($testo("$cedente/Sede/Comune"), 60),
                'provincia' => $limita($testo("$cedente/Sede/Provincia"), 2),
                'nazione' => $limita($testo("$cedente/Sede/Nazione"), 2) ?? 'IT',
            ],
            'fatture' => $fatture,
        ];
    }

    /**
     * Conto e modo di pagamento. Con più rate, o con un importo diverso dal
     * dovuto, la fattura non si può pagare per intero a occhi chiusi.
     *
     * @return array{iban: string|null, modalita_pagamento: string|null, pagamento_diverso: bool}
     */
    private function pagamento(DOMXPath $xpath, \DOMNode $corpo, float $dovuto): array
    {
        $valori = function (string $campo) use ($xpath, $corpo): array {
            $trovati = [];
            foreach ($xpath->query('DatiPagamento/DettaglioPagamento/'.$campo, $corpo) ?: [] as $nodo) {
                $trovati[] = trim((string) $nodo->textContent);
            }

            return array_values(array_filter($trovati, fn (string $v) => $v !== ''));
        };
        $iban = array_values(array_unique(array_filter(array_map(Iban::pulito(...), $valori('IBAN')), fn (?string $i) => $i !== null && Iban::valido($i))));
        $modi = array_values(array_unique($valori('ModalitaPagamento')));
        $importi = array_map('floatval', $valori('ImportoPagamento'));

        return [
            // Con due conti diversi sceglie una persona
            'iban' => count($iban) === 1 ? $iban[0] : null,
            'modalita_pagamento' => count($modi) === 1 && isset(FatturaRicevuta::MODALITA[$modi[0]]) ? $modi[0] : null,
            'pagamento_diverso' => count($importi) > 1 || count($modi) > 1 || count($iban) > 1
                || trim((string) $xpath->evaluate('string(DatiPagamento/CondizioniPagamento)', $corpo)) === 'TP01'
                || ($importi !== [] && abs(abs($importi[0]) - $dovuto) >= 0.01),
        ];
    }

    private function apri(string $xml): DOMXPath
    {
        // Niente DOCTYPE: una fattura non ne ha, e chiuderebbe la porta alle entità esterne
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new InvalidArgumentException('Il file non è una fattura elettronica ordinaria.');
        }

        $precedente = libxml_use_internal_errors(true);
        $documento = new DOMDocument;
        $letto = $xml !== '' && $documento->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($precedente);

        if (! $letto || $documento->documentElement?->localName !== 'FatturaElettronica') {
            throw new InvalidArgumentException('Il file non è una fattura elettronica ordinaria.');
        }

        return new DOMXPath($documento);
    }

    /**
     * Contenuto di un file firmato CAdES (.p7m), anche in base64. La firma non
     * si verifica: il file arriva dal portale dell'Agenzia, che l'ha già fatto.
     */
    private function togliFirma(string $contenuto): string
    {
        $binario = base64_decode((string) preg_replace('/\s+/', '', $contenuto), true);
        $cartella = sys_get_temp_dir();
        $ingresso = (string) tempnam($cartella, 'p7m');
        $uscita = (string) tempnam($cartella, 'xml');

        try {
            file_put_contents($ingresso, $binario !== false ? $binario : $contenuto);
            $letto = openssl_cms_verify(
                input_filename: $ingresso,
                flags: OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_NOSIGS | OPENSSL_CMS_BINARY,
                content: $uscita,
                encoding: OPENSSL_ENCODING_DER,
            );

            return $letto === true ? (string) file_get_contents($uscita) : '';
        } finally {
            @unlink($ingresso);
            @unlink($uscita);
        }
    }
}

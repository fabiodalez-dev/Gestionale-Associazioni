<?php

namespace App\Support;

/**
 * Riepilogo di un'importazione di codici da file (issue #66): conteggio per
 * esito e righe non riuscite (numero di riga, codice, messaggio), da
 * mostrare in flash nella pagina di partenza.
 *
 * Tiene anche l'insieme dei codici già letti: dalla seconda occorrenza di
 * uno stesso codice (confrontato dopo la normalizzazione del chiamante) la
 * riga conta come "ripetuto", senza nessuna scrittura.
 */
final class RiepilogoLettureFile
{
    /** Righe non riuscite mostrate al massimo nel riepilogo. */
    public const MAX_ERRORI = 100;

    /** @var array<string, true> */
    private array $letti = [];

    /** @var array<string, int> */
    private array $conteggi;

    /** @var list<array{riga: int, codice: string, messaggio: string}> */
    private array $errori = [];

    /**
     * Ingressi registrati con un avviso (es. certificato medico scaduto in
     * modalità "avviso"): arrivano già filtrati per chi può vedere il socio.
     *
     * @var list<array{riga: int, codice: string, socio: string, avviso: string}>
     */
    private array $avvisi = [];

    public function __construct()
    {
        $this->conteggi = array_fill_keys(EsitoLettura::ESITI, 0);
    }

    /**
     * Segna il codice come letto; true (e riga contata come "ripetuto") se
     * la stessa chiave è già comparsa nel file.
     */
    public function ripetuto(string $chiave): bool
    {
        if (isset($this->letti[$chiave])) {
            $this->conteggi[EsitoLettura::RIPETUTO]++;

            return true;
        }

        $this->letti[$chiave] = true;

        return false;
    }

    public function aggiungi(int $riga, string $codice, EsitoLettura $esito): void
    {
        $this->conteggi[$esito->esito] = ($this->conteggi[$esito->esito] ?? 0) + 1;

        if (in_array($esito->esito, [EsitoLettura::NON_TROVATO, EsitoLettura::NON_VALIDO], true)
            && count($this->errori) < self::MAX_ERRORI) {
            $this->errori[] = ['riga' => $riga, 'codice' => mb_substr($codice, 0, 80), 'messaggio' => $esito->messaggio];
        }

        $avvisi = $esito->corpo['avvisi'] ?? [];
        if (is_array($avvisi) && $avvisi !== [] && count($this->avvisi) < self::MAX_ERRORI) {
            $socio = is_array($esito->corpo['socio'] ?? null) ? $esito->corpo['socio'] : [];
            $this->avvisi[] = [
                'riga' => $riga,
                'codice' => mb_substr($codice, 0, 80),
                'socio' => trim(($socio['cognome'] ?? '').' '.($socio['nome'] ?? '')),
                'avviso' => implode(' ', array_map('strval', $avvisi)),
            ];
        }
    }

    /**
     * @return array{titolo: string, conteggi: array<string, int>, errori: list<array{riga: int, codice: string, messaggio: string}>, avvisi: list<array{riga: int, codice: string, socio: string, avviso: string}>}
     */
    public function perSessione(string $titolo): array
    {
        return [
            'titolo' => $titolo,
            'conteggi' => $this->conteggi,
            'errori' => $this->errori,
            'avvisi' => $this->avvisi,
        ];
    }
}

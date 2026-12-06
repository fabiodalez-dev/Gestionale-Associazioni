<?php

namespace App\Services\Soci;

use App\Models\Socio;

/**
 * Abbinamento di una riga di un file a un socio esistente
 * dell'associazione, condiviso dagli import (#56).
 *
 * Cerca per ciascuna chiave nell'ordine indicato (di default codice
 * fiscale normalizzato, poi email senza distinzione di maiuscole, poi
 * numero socio), soci nel cestino compresi. Restituisce il primo socio
 * trovato, la chiave che l'ha trovato e i conflitti: le chiavi della riga
 * che portano a un socio DIVERSO (es. il CF indica il socio A e l'email
 * il socio B). Il chiamante decide cosa fare di conflitti e cestino.
 */
class AbbinamentoSocio
{
    public const CHIAVE_CODICE_FISCALE = 'codice_fiscale';

    public const CHIAVE_EMAIL = 'email';

    public const CHIAVE_NUMERO_SOCIO = 'numero_socio';

    public const ORDINE_PREDEFINITO = [
        self::CHIAVE_CODICE_FISCALE,
        self::CHIAVE_EMAIL,
        self::CHIAVE_NUMERO_SOCIO,
    ];

    /**
     * @param  array<string, mixed>  $dati  valori della riga (codice_fiscale, email, numero_socio)
     * @param  list<string>  $ordine  chiavi da usare, in ordine di priorità
     * @return array{socio: Socio|null, chiave: string|null, conflitti: array<string, Socio>}
     */
    public function trova(string $associazioneId, array $dati, array $ordine = self::ORDINE_PREDEFINITO): array
    {
        $trovati = [];

        foreach ($ordine as $chiave) {
            $valore = $this->valore($chiave, $dati[$chiave] ?? null);

            if ($valore === null) {
                continue;
            }

            $socio = $this->cerca($associazioneId, $chiave, $valore);

            if ($socio !== null) {
                $trovati[$chiave] = $socio;
            }
        }

        if ($trovati === []) {
            return ['socio' => null, 'chiave' => null, 'conflitti' => []];
        }

        $chiave = array_key_first($trovati);
        $socio = $trovati[$chiave];

        return [
            'socio' => $socio,
            'chiave' => $chiave,
            'conflitti' => array_filter($trovati, fn (Socio $altro) => $altro->id !== $socio->id),
        ];
    }

    private function valore(string $chiave, mixed $valore): ?string
    {
        $testo = trim((string) $valore);

        if ($testo === '') {
            return null;
        }

        return match ($chiave) {
            self::CHIAVE_CODICE_FISCALE => strtoupper($testo),
            self::CHIAVE_EMAIL => mb_strtolower($testo),
            default => $testo,
        };
    }

    private function cerca(string $associazioneId, string $chiave, string $valore): ?Socio
    {
        $query = Socio::query()->withTrashed()->forAssociazione($associazioneId);

        // MySQL/MariaDB confrontano già senza maiuscole (collation *_ci) e
        // con il confronto diretto usano gli indici unique su
        // (associazione_id, email|codice_fiscale): UPPER()/LOWER() sulla
        // colonna obbligherebbe a scorrere tutti i soci per ogni riga
        $colonnaCi = in_array($query->getModel()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true);

        match ($chiave) {
            self::CHIAVE_CODICE_FISCALE => $colonnaCi
                ? $query->where('codice_fiscale', $valore)
                : $query->whereRaw('UPPER(codice_fiscale) = ?', [$valore]),
            self::CHIAVE_EMAIL => $colonnaCi
                ? $query->where('email', $valore)
                : $query->whereRaw('LOWER(email) = ?', [$valore]),
            self::CHIAVE_NUMERO_SOCIO => $query->where('numero_socio', $valore),
            default => throw new \InvalidArgumentException("Chiave di abbinamento sconosciuta: {$chiave}"),
        };

        // A parità di chiave (dati storici sporchi) vince il socio attivo
        return $query->orderByRaw('deleted_at IS NOT NULL')->orderBy('created_at')->first();
    }
}

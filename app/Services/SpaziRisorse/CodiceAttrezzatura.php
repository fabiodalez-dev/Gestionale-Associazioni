<?php

namespace App\Services\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use Illuminate\Support\Facades\DB;

/**
 * Codice inventario delle attrezzature (issue #64 e #65).
 *
 * Formato: ATT-000001, progressivo per associazione. Il codice è unico per
 * associazione (vincolo sul database) e si confronta senza distinguere
 * maiuscole e minuscole: le letture di scanner e lettori USB arrivano
 * normalizzate in maiuscolo.
 */
class CodiceAttrezzatura
{
    public const PREFISSO = 'ATT-';

    public const CIFRE = 6;

    /**
     * Codice ripulito come viene salvato: spazi esterni tolti, maiuscolo.
     */
    public static function normalizza(?string $codice): string
    {
        return mb_strtoupper(trim((string) $codice));
    }

    public static function formatta(int $progressivo): string
    {
        return self::PREFISSO.str_pad((string) $progressivo, self::CIFRE, '0', STR_PAD_LEFT);
    }

    /**
     * Prossimo codice libero dell'associazione: il massimo progressivo ATT-
     * già usato più uno. Chiamato dentro una transazione blocca la riga
     * dell'associazione, così due creazioni concorrenti non ricevono lo
     * stesso codice (il vincolo unique resta comunque l'ultima difesa).
     */
    public function prossimo(string $associazioneId): string
    {
        if (DB::transactionLevel() > 0) {
            Associazione::query()->whereKey($associazioneId)->lockForUpdate()->value('id');
        }

        $massimo = 0;
        Attrezzatura::allTenants()
            ->where('associazione_id', $associazioneId)
            ->where('codice_inventario', 'like', self::PREFISSO.'%')
            ->pluck('codice_inventario')
            ->each(function (?string $codice) use (&$massimo): void {
                if ($codice !== null && preg_match('/^'.preg_quote(self::PREFISSO, '/').'(\d+)$/', $codice, $m) === 1) {
                    $massimo = max($massimo, (int) $m[1]);
                }
            });

        return self::formatta($massimo + 1);
    }

    /**
     * Attrezzatura dell'associazione corrente con il codice letto, o null.
     */
    public function risolvi(string $letto): ?Attrezzatura
    {
        $codice = self::normalizza($letto);
        if ($codice === '') {
            return null;
        }

        return Attrezzatura::query()->where('codice_inventario', $codice)->first();
    }
}

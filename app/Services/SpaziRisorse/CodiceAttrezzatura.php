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
     * URL della scheda dell'attrezzatura, stampato nel QR dell'etichetta.
     * Non è firmato: la scheda richiede login e permesso spazi.view.
     */
    public function urlQr(Attrezzatura $attrezzatura): string
    {
        return route('attrezzature.show', $attrezzatura);
    }

    /**
     * Attrezzatura dell'associazione corrente letta da un'etichetta, o null.
     * Accetta sia l'URL della scheda (dal QR) sia il codice nudo (dal
     * Code 128 o digitato), senza distinguere maiuscole e minuscole.
     */
    public function risolvi(string $letto): ?Attrezzatura
    {
        $letto = trim($letto);
        if ($letto === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $letto) === 1) {
            $percorso = (string) parse_url($letto, PHP_URL_PATH);
            if (preg_match('#/attrezzature/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/?$#i', $percorso, $m) === 1) {
                return Attrezzatura::query()->find(strtolower($m[1]));
            }

            return null;
        }

        return Attrezzatura::query()->where('codice_inventario', self::normalizza($letto))->first();
    }
}

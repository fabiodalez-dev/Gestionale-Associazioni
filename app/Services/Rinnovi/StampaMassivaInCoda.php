<?php

namespace App\Services\Rinnovi;

use App\Jobs\CompletaStampaMassivaTessere;
use App\Jobs\RenderBloccoTessere;
use App\Models\Associazione;
use App\Models\Utente;
use App\Notifications\Rinnovi\StampaMassivaTesserePronta;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Tessere\FormatoStampaTessera;
use App\Support\OraItaliana;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Stampa massiva tessere in coda (#58), oltre la soglia della stampa nella
 * richiesta: la richiesta fissa l'elenco delle tessere (con i filtri e il
 * perimetro dell'utente) e mette in coda una catena di job, uno per blocco
 * di TESSERE_PER_BLOCCO tessere (ognuno scrive il suo PDF), poi un job
 * finale che fa lo ZIP e avvisa chi ha chiesto la stampa con un link
 * firmato. Su hosting condiviso la coda la smaltisce il cron
 * (queue:work --stop-when-empty), un blocco alla volta.
 *
 * I job stanno sulla coda dedicata CODA: un blocco dura fino a
 * RenderBloccoTessere::$timeout secondi, più del tempo che il cron di
 * riserva dal web (CronDiRiserva) ha per richiesta, e ucciso a metà
 * fallirebbe la stampa. Il cron di riserva elabora solo la coda
 * predefinita; questa la elaborano il worker e il cron veri
 * (StatoCron::code()).
 *
 * Ogni stampa è un "lotto": una cartella sotto PdfABlocchi::CARTELLA_TMP
 * con un lotto.json (utente, associazione, file, formato) che il download
 * controlla. Il formato di stampa (issue #47) scelto alla richiesta passa
 * a ogni job di blocco.
 * La pulizia giornaliera dei temporanei la cancella dopo
 * PdfABlocchi::ORE_CONSERVAZIONE_TMP ore, quindi il link dura altrettanto.
 */
class StampaMassivaInCoda
{
    public const MANIFESTO = 'lotto.json';

    /** Coda della stampa massiva, fuori dal cron di riserva dal web. */
    public const CODA = 'stampa';

    public function __construct(private readonly PdfABlocchi $pdf) {}

    /**
     * @param  list<string>  $ids  tessere da stampare, nell'ordine di stampa
     * @return string id del lotto
     */
    public function avvia(Associazione $associazione, Utente $utente, array $ids, FormatoStampaTessera $formato = FormatoStampaTessera::A4): string
    {
        $cartella = $this->pdf->nuovaCartella();
        $lotto = basename($cartella);
        $nomeBase = 'tessere_'.OraItaliana::adesso()->format('Ymd_His');

        File::put($cartella.'/'.self::MANIFESTO, (string) json_encode([
            'utente_id' => $utente->id,
            'associazione_id' => $associazione->id,
            'file' => $nomeBase.'.zip',
            'tessere' => count($ids),
            'formato' => $formato->value,
        ]));

        $jobs = [];
        foreach (array_chunk($ids, StampaMassivaTessereService::TESSERE_PER_BLOCCO) as $indice => $blocco) {
            $jobs[] = new RenderBloccoTessere($associazione->id, $blocco, $lotto, $indice + 1, $formato->value);
        }
        $jobs[] = new CompletaStampaMassivaTessere($lotto, count($jobs));

        $utenteId = $utente->id;
        Bus::chain($jobs)
            ->onQueue(self::CODA)
            ->catch(function (Throwable $e) use ($utenteId, $lotto): void {
                Utente::query()->find($utenteId)?->notify(new StampaMassivaTesserePronta($lotto, null, 0));
            })
            ->dispatch();

        return $lotto;
    }

    /**
     * Cartella del lotto, se esiste; null per un id non valido.
     */
    public function cartella(string $lotto): ?string
    {
        if (preg_match('/^[0-9a-f-]{36}$/', $lotto) !== 1) {
            return null;
        }

        $cartella = storage_path('app/'.PdfABlocchi::CARTELLA_TMP.'/'.$lotto);

        return File::isDirectory($cartella) ? $cartella : null;
    }

    /**
     * @return array{utente_id: string, associazione_id: string, file: string, tessere: int, formato: string}|null
     */
    public function manifesto(string $lotto): ?array
    {
        $cartella = $this->cartella($lotto);

        if ($cartella === null || ! File::exists($cartella.'/'.self::MANIFESTO)) {
            return null;
        }

        $dati = json_decode((string) File::get($cartella.'/'.self::MANIFESTO), true);

        if (! is_array($dati) || ! isset($dati['utente_id'], $dati['associazione_id'], $dati['file'], $dati['tessere'])) {
            return null;
        }

        return [
            'utente_id' => (string) $dati['utente_id'],
            'associazione_id' => (string) $dati['associazione_id'],
            'file' => (string) $dati['file'],
            'tessere' => (int) $dati['tessere'],
            'formato' => FormatoStampaTessera::daValore(isset($dati['formato']) ? (string) $dati['formato'] : null)->value,
        ];
    }

    /**
     * Link firmato al download, valido finché la pulizia non cancella il lotto.
     */
    public function urlDownload(string $lotto): string
    {
        return URL::temporarySignedRoute(
            'tessere.stampa-massiva.scarica',
            now()->addHours(PdfABlocchi::ORE_CONSERVAZIONE_TMP),
            ['lotto' => $lotto],
        );
    }
}

<?php

namespace App\Services\Privacy;

use App\Models\Account;
use App\Models\MessaggioSegreteria;
use App\Models\RichiestaSegreteria;
use App\Models\RimborsoSpese;
use App\Models\RispostaModulo;
use App\Models\Socio;
use App\Services\VolontariTurni\RelazioneTurno;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Spatie\PersonalDataExport\PersonalDataSelection;
use Spatie\PersonalDataExport\Zip;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/**
 * Contenuto dell'archivio dei dati personali (dati.json, riepilogo.pdf,
 * documenti/...) e generazione immediata per la segreteria.
 */
class ArchivioDatiPersonali
{
    /** Nome dei file sul disco: <id titolare>_<timestamp>_<64 caratteri casuali>.zip */
    public const FORMATO_NOME = '/^[0-9a-f-]{36}_\d{10}_[A-Za-z0-9]{64}\.zip$/';

    private const ACCESSI_NEL_PDF = 20;

    public function __construct(private DatiPersonali $dati) {}

    /**
     * Un anno di accessi sono centinaia di tabelle, e il PDF non starebbe nella
     * memoria di molti hosting: qui il totale e gli ultimi, tutti in dati.json.
     *
     * @param  array<string, mixed>  $dati
     * @return array<string, mixed>
     */
    private function perPdf(array $dati): array
    {
        if (isset($dati['account_collegati'])) {
            $dati['account_collegati'] = array_map($this->perPdf(...), $dati['account_collegati']);
        }
        $accessi = collect($dati['accessi'] ?? []);
        if ($accessi->count() > self::ACCESSI_NEL_PDF) {
            $dati['accessi'] = $accessi->sortByDesc('created_at')->take(self::ACCESSI_NEL_PDF)
                ->map(fn (array $a): string => implode(', ', array_filter([$a['created_at']?->timezone('Europe/Rome')->format('d/m/Y H:i'), $a['esito'], $a['ip'], $a['user_agent']])))
                ->prepend('In tutto '.$accessi->count().': qui gli ultimi '.self::ACCESSI_NEL_PDF.', l\'elenco completo è in dati.json.')->values()->all();
        }

        return $dati;
    }

    public function riempi(PersonalDataSelection $selezione, Socio|Account $titolare): void
    {
        $dati = $titolare instanceof Socio ? $this->dati->socio($titolare) : $this->dati->account($titolare);

        $selezione->add('dati.json', $dati);
        $selezione->add('riepilogo.pdf', Pdf::loadView('privacy.dati-personali-pdf', [
            'titolare' => $titolare,
            'dati' => $this->perPdf($dati),
        ])->output());

        if ($titolare instanceof Socio) {
            $disco = Storage::disk('local');
            $foto = $titolare->getFirstMedia(Socio::COLLEZIONE_FOTO);
            if ($foto !== null && is_file($foto->getPath())) {
                $selezione->add('foto/'.$foto->file_name, (string) file_get_contents($foto->getPath()));
            }

            foreach ($titolare->documenti()->get() as $documento) {
                if (filled($documento->percorso_file) && $disco->exists($documento->percorso_file)) {
                    $selezione->add($this->dati->percorsoDocumento($documento), (string) $disco->get($documento->percorso_file));
                }
            }

            // Scontrini e ricevute allegati ai rimborsi, con la nota spese se è già stata fatta
            foreach (RimborsoSpese::query()->withoutGlobalScopes()->with('media')->where('socio_id', $titolare->id)->get() as $rimborso) {
                foreach ($rimborso->media as $file) {
                    if (is_file($file->getPath())) {
                        $selezione->add(DatiPersonali::percorsoRimborso($rimborso, $file), (string) file_get_contents($file->getPath()));
                    }
                }
            }

            // Foto e tracce caricate dopo i turni
            foreach (RelazioneTurno::fileDi($titolare) as $file) {
                if (is_file($file->getPath())) {
                    $selezione->add(DatiPersonali::percorsoTurno($file), (string) file_get_contents($file->getPath()));
                }
            }

            foreach (RispostaModulo::query()->withoutGlobalScopes()->with('media')->where('socio_id', $titolare->id)->get() as $risposta) {
                foreach ($risposta->media as $file) {
                    if (is_file($file->getPath())) {
                        $selezione->add('moduli/'.$risposta->id.'/'.$file->file_name, (string) file_get_contents($file->getPath()));
                    }
                }
            }
        }

        // Gli allegati dei messaggi alla segreteria: quelli scritti da chi ha la tutela solo nei suoi dati
        $richieste = $titolare instanceof Socio ? ['socio_id' => $titolare->id, 'da_tutore' => false] : ['account_id' => $titolare->id];
        foreach (MessaggioSegreteria::query()->withoutGlobalScopes()->with('media')->whereIn('richiesta_id', RichiestaSegreteria::query()->withoutGlobalScopes()->where($richieste)->select('id'))->get() as $messaggio) {
            $file = $messaggio->allegato();
            if ($file !== null && is_file($file->getPath())) {
                $selezione->add(DatiPersonali::percorsoAllegato($messaggio, $file), (string) file_get_contents($file->getPath()));
            }
        }
    }

    /**
     * Crea l'archivio subito (export richiesto alla segreteria) e ne restituisce
     * il percorso in una cartella temporanea, da cancellare dopo il download.
     *
     * @return array{0: string, 1: TemporaryDirectory}
     */
    public function creaOra(Socio|Account $titolare): array
    {
        $cartella = (new TemporaryDirectory)->create();
        $selezione = (new PersonalDataSelection($cartella))->forUser($titolare);
        $this->riempi($selezione, $titolare);

        return [Zip::createForPersonalData($selezione, $cartella)->path(), $cartella];
    }
}

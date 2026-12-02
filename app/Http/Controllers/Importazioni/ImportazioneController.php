<?php

namespace App\Http\Controllers\Importazioni;

use App\Http\Controllers\Controller;
use App\Models\Importazione;
use App\Models\ImportazioneErrore;
use App\Models\Socio;
use App\Support\CellaSicura;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Storico degli import da file (#55): elenco, dettaglio con gli errori per
 * riga e colonna, CSV delle righe scartate da correggere e reimportare.
 * Stesso permesso degli import (SocioPolicy::create); il tenant è filtrato
 * dal global scope di Importazione (un'importazione di un'altra
 * associazione risponde 404).
 */
class ImportazioneController extends Controller
{
    use AuthorizesRequests;

    /** Colonne aggiunte in coda al CSV degli errori. */
    public const COLONNE_ERRORI = ['riga_originale', 'colonne_errate', 'motivi'];

    public function index(): View
    {
        $this->authorize('create', Socio::class);

        return view('importazioni.index', [
            'importazioni' => Importazione::query()
                ->with('utente')
                ->latest()
                ->paginate(25),
        ]);
    }

    public function show(Importazione $importazione): View
    {
        $this->authorize('create', Socio::class);

        $importazione->load('utente');

        return view('importazioni.show', [
            'importazione' => $importazione,
            'errori' => $importazione->errori()->paginate(50),
        ]);
    }

    /**
     * Una riga per riga scartata: intestazioni e valori grezzi del file
     * originale, poi riga_originale, colonne_errate e motivi. Le colonne in
     * più non vengono riconosciute dall'import e restano fuori, quindi il
     * file corretto si reimporta così com'è.
     */
    public function erroriCsv(Importazione $importazione): StreamedResponse
    {
        $this->authorize('create', Socio::class);

        $intestazioni = array_values($importazione->intestazioni ?? []);
        $nomeFile = 'errori-import-'.$importazione->created_at?->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($importazione, $intestazioni): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga([...$intestazioni, ...self::COLONNE_ERRORI]), ';');

            /** @var Collection<int, Collection<int, ImportazioneErrore>> $perRiga */
            $perRiga = $importazione->errori()->get()->groupBy('riga');

            foreach ($perRiga as $riga => $errori) {
                $celle = array_pad(array_values($errori->first()?->dati ?? []), count($intestazioni), '');

                fputcsv($out, CellaSicura::riga([
                    ...array_map(fn ($cella) => $cella === null ? '' : (string) $cella, $celle),
                    (string) $riga,
                    $errori->pluck('colonna')->filter()->unique()->implode(', '),
                    $errori->pluck('motivo')->implode(' | '),
                ]), ';');
            }

            fclose($out);
        }, $nomeFile, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

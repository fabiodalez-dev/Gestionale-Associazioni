<?php

namespace App\Http\Controllers\Importazioni;

use App\Http\Controllers\Controller;
use App\Models\Importazione;
use App\Models\ImportazioneErrore;
use App\Models\Socio;
use App\Services\RegistroAttivita\Annota;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use App\Support\PerimetroSedi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Storico degli import da file (#55): elenco, dettaglio con gli errori per
 * riga e colonna, CSV delle righe scartate da correggere e reimportare.
 * Stesso permesso degli import (SocioPolicy::create); il tenant è filtrato
 * dal global scope di Importazione (un'importazione di un'altra
 * associazione risponde 404).
 *
 * Le importazioni contengono le righe grezze scartate (dati personali di
 * soci di qualunque sede): chi è limitato ad alcune sedi (PerimetroSedi)
 * vede solo le proprie, le altre rispondono 404.
 */
class ImportazioneController extends Controller
{
    use AuthorizesRequests;

    /** Colonne aggiunte in coda al CSV degli errori. */
    public const COLONNE_ERRORI = ['riga_originale', 'colonne_errate', 'motivi'];

    /** Errori letti per query nel CSV degli errori. */
    private const ERRORI_PER_BLOCCO = 500;

    public function index(): View
    {
        $this->authorize('create', Socio::class);

        return view('importazioni.index', [
            'importazioni' => $this->visibili()
                ->with('utente')
                ->latest()
                ->paginate(25),
        ]);
    }

    public function show(Importazione $importazione): View
    {
        $this->authorize('create', Socio::class);
        $this->verificaPerimetro($importazione);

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
        $this->verificaPerimetro($importazione);

        Annota::esportazione(Socio::class, 'Righe scartate di un\'importazione', $importazione->errori()->distinct()->count('riga'));

        $intestazioni = $importazione->intestazioni ?? [];
        $nomeFile = 'errori-import-'.OraItaliana::di($importazione->created_at)?->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($importazione, $intestazioni): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga([...$intestazioni, ...self::COLONNE_ERRORI]), ';');

            // A blocchi ordinati per riga (un import a blocchi può lasciare
            // decine di migliaia di errori): in memoria solo un blocco e gli
            // errori della riga in corso, scritta quando arriva la successiva
            /** @var list<ImportazioneErrore> $errori */
            $errori = [];
            foreach ($importazione->errori()->lazy(self::ERRORI_PER_BLOCCO) as $errore) {
                if ($errori !== [] && $errori[0]->riga !== $errore->riga) {
                    $this->scriviRigaErrori($out, $intestazioni, $errori);
                    $errori = [];
                }
                $errori[] = $errore;
            }
            if ($errori !== []) {
                $this->scriviRigaErrori($out, $intestazioni, $errori);
            }

            fclose($out);
        }, $nomeFile, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Una riga del CSV degli errori: celle grezze della riga del file, poi
     * riga_originale, colonne_errate e motivi.
     *
     * @param  resource  $out
     * @param  list<string>  $intestazioni
     * @param  non-empty-list<ImportazioneErrore>  $errori  errori della stessa riga
     */
    private function scriviRigaErrori($out, array $intestazioni, array $errori): void
    {
        $celle = array_pad($errori[0]->dati ?? [], count($intestazioni), '');

        // Celle oltre l'ultima intestazione (colonne senza titolo, tagliate
        // dall'intestazione salvata): sposterebbero riga_originale,
        // colonne_errate e motivi sotto le colonne sbagliate
        if ($intestazioni !== []) {
            $celle = array_slice($celle, 0, count($intestazioni));
        }

        $perRiga = collect($errori);

        fputcsv($out, CellaSicura::riga([
            ...array_map(fn ($cella) => $cella === null ? '' : (string) $cella, $celle),
            (string) $errori[0]->riga,
            $perRiga->pluck('colonna')->filter()->unique()->implode(', '),
            $perRiga->pluck('motivo')->implode(' | '),
        ]), ';');
    }

    /**
     * Importazioni che l'utente può vedere: tutte, o solo le sue se è
     * limitato ad alcune sedi.
     *
     * @return Builder<Importazione>
     */
    private function visibili(): Builder
    {
        return Importazione::query()
            ->when(PerimetroSedi::limitato(), fn (Builder $query) => $query->where('utente_id', auth()->id()));
    }

    private function verificaPerimetro(Importazione $importazione): void
    {
        abort_unless($this->visibili()->whereKey($importazione->getKey())->exists(), 404);
    }
}

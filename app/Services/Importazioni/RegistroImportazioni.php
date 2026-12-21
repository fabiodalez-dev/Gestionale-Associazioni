<?php

namespace App\Services\Importazioni;

use App\Models\Associazione;
use App\Models\Importazione;
use App\Models\ImportazioneErrore;
use App\Models\Utente;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Storico degli import da file (#55): esegue l'import misurandone la durata
 * (hrtime) e salva chi l'ha fatto, il file, i conteggi e gli errori riga
 * per riga, per colonna.
 *
 * L'import passato come closure restituisce un esito con i conteggi e le
 * righe scartate nel formato dei resoconti degli import:
 * {riga, errori, campi?: campo => messaggi, valori?: campo => valore grezzo,
 * celle?: riga grezza}. La chiave "_riga" di campi indica un errore
 * dell'intera riga e viene salvata con colonna null.
 *
 * @phpstan-type EsitoImport array{righe_lette: int, create?: int, aggiornate?: int, scartate?: int, invariate?: int, non_trovate?: int, intestazioni?: list<string>|null, errori?: list<array<string, mixed>>}
 */
class RegistroImportazioni
{
    /** Chiave dei messaggi che riguardano l'intera riga. */
    public const RIGA_INTERA = '_riga';

    /**
     * @param  Closure(): EsitoImport  $esegui
     */
    public function registra(Associazione $associazione, string $tipo, string $nomeFile, Closure $esegui): Importazione
    {
        // Import e storico nella stessa transazione (quella dell'import
        // diventa un savepoint): se il salvataggio dello storico fallisce
        // non restano soci scritti senza traccia, e il file in attesa può
        // essere confermato di nuovo senza doppie scritture
        return DB::transaction(function () use ($associazione, $tipo, $nomeFile, $esegui): Importazione {
            $inizio = hrtime(true);
            $esito = $esegui();
            $durataMs = (int) round((hrtime(true) - $inizio) / 1_000_000);

            $importazione = $this->nuova($associazione, $tipo, $nomeFile);
            $importazione->fill([
                'intestazioni' => $esito['intestazioni'] ?? null,
                'righe_lette' => $esito['righe_lette'],
                'create' => $esito['create'] ?? 0,
                'aggiornate' => $esito['aggiornate'] ?? 0,
                'scartate' => $esito['scartate'] ?? 0,
                'invariate' => $esito['invariate'] ?? 0,
                'non_trovate' => $esito['non_trovate'] ?? 0,
                'durata_ms' => $durataMs,
            ]);
            $importazione->save();

            $this->salvaErrori($importazione, $esito['errori'] ?? []);

            return $importazione;
        });
    }

    /**
     * Importazione non ancora salvata, con associazione e utente corrente.
     */
    public function nuova(Associazione $associazione, string $tipo, string $nomeFile): Importazione
    {
        $utente = auth()->user();

        $importazione = new Importazione([
            'tipo' => $tipo,
            'nome_file' => mb_substr($nomeFile, 0, 255),
        ]);
        $importazione->associazione_id = $associazione->id;
        $importazione->utente_id = $utente instanceof Utente ? $utente->id : null;

        return $importazione;
    }

    /**
     * Aggiunge a un'importazione in corso l'esito di un blocco (#57):
     * conteggi e durata si sommano, gli errori si accodano. Va chiamato
     * nella stessa transazione del blocco.
     *
     * @param  EsitoImport  $esito
     */
    public function aggiungiBlocco(Importazione $importazione, array $esito, int $durataMs): void
    {
        foreach (['create', 'aggiornate', 'scartate', 'invariate', 'non_trovate'] as $contatore) {
            $importazione->{$contatore} += $esito[$contatore] ?? 0;
        }

        $importazione->righe_lette += $esito['righe_lette'];
        $importazione->durata_ms += $durataMs;
        $importazione->save();

        $this->salvaErrori($importazione, $esito['errori'] ?? []);
    }

    /**
     * @param  list<array<string, mixed>>  $errori
     */
    private function salvaErrori(Importazione $importazione, array $errori): void
    {
        $righe = [];
        foreach ($errori as $errore) {
            foreach ($this->erroriPerColonna($errore) as $riga) {
                $righe[] = $riga + ['importazione_id' => $importazione->id];
            }
        }

        foreach (array_chunk($righe, 200) as $blocco) {
            ImportazioneErrore::query()->insert($blocco);
        }
    }

    /**
     * Una riga di importazioni_errori per colonna con problemi.
     *
     * @param  array<string, mixed>  $errore
     * @return list<array{riga: int, colonna: string|null, motivo: string, valore: string|null, dati: string|null}>
     */
    private function erroriPerColonna(array $errore): array
    {
        $campi = $errore['campi'] ?? [self::RIGA_INTERA => $errore['errori'] ?? []];
        $dati = isset($errore['celle']) ? json_encode(array_values($errore['celle']), JSON_UNESCAPED_UNICODE) : null;
        $righe = [];

        foreach ($campi as $campo => $messaggi) {
            $colonna = $campo === self::RIGA_INTERA ? null : (string) $campo;
            $valore = $colonna === null ? null : ($errore['valori'][$colonna] ?? null);

            $righe[] = [
                'riga' => (int) $errore['riga'],
                'colonna' => $colonna !== null ? mb_substr($colonna, 0, 100) : null,
                'motivo' => implode(' ', (array) $messaggi),
                'valore' => $valore === null || $valore === '' ? null : (string) $valore,
                'dati' => $dati,
            ];
        }

        return $righe;
    }
}

<?php

namespace App\Services\Importazioni;

use App\Imports\ColonnaSociImport;
use App\Imports\SociImport;
use App\Models\Associazione;
use App\Models\Importazione;
use App\Models\Socio;
use App\Services\Soci\NumeroProgressivoService;
use App\Services\Soci\SocioActivityLogger;
use App\Support\CellaSicura;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Import soci a blocchi (#57), per l'hosting condiviso (max_execution_time
 * di 30-60 s, 128 MB): il file confermato resta su disco legato a
 * un'Importazione "in corso" e ogni passo importa RIGHE_PER_BLOCCO righe,
 * leggendo dal file solo quelle (filtro di lettura).
 *
 * Ogni passo è una transazione sola: righe del blocco, conteggi, errori e
 * riga da cui ripartire si salvano insieme, con l'importazione bloccata
 * (lockForUpdate) perché due schede non facciano lo stesso blocco. Se il
 * passo si interrompe a metà (timeout, errore) non resta nulla del blocco
 * e il passo successivo lo rifà da capo: nessuna riga duplicata. In più
 * l'import è idempotente (#56), quindi anche un blocco rifatto troverebbe
 * i soci già presenti.
 *
 * Fra un blocco e l'altro sopravvivono, in stato_blocchi, i soci toccati
 * (i doppioni del file si riconoscono anche fra blocchi diversi), i numeri
 * socio scritti nel file, letti all'avvio dalla sola colonna del numero, e
 * gli avvisi sul codice fiscale (#59) delle righe importate: questi restano
 * anche a import chiuso e compaiono nel dettaglio dell'importazione.
 */
class ImportSociABlocchi
{
    /** Righe del file per passo. */
    public const RIGHE_PER_BLOCCO = 200;

    /** Ore senza passi dopo le quali un import in corso si considera abbandonato. */
    public const ORE_ABBANDONO = 48;

    private const DISK = 'local';

    public function __construct(
        private readonly RegistroImportazioni $registro,
        private readonly NumeroProgressivoService $progressivi,
        private readonly SocioActivityLogger $activityLogger,
    ) {}

    /**
     * Registra l'import confermato come "in corso", dalla riga 2 del file.
     *
     * @param  array{percorso: string, tipo: string, nome_file: string, intestazioni: list<string>, mappatura: array<int, string|null>}  $file
     */
    public function avvia(Associazione $associazione, array $file): Importazione
    {
        $importazione = $this->registro->nuova($associazione, Importazione::TIPO_SOCI, $file['nome_file']);
        $importazione->fill([
            'stato' => Importazione::STATO_IN_CORSO,
            'intestazioni' => $file['intestazioni'],
        ]);
        $importazione->percorso_file = $file['percorso'];
        $importazione->formato_file = $file['tipo'];
        $importazione->mappatura = $file['mappatura'];
        $importazione->riga_successiva = 2;
        $importazione->righe_totali = $this->contaRighe($file['percorso'], $file['tipo']);
        $importazione->stato_blocchi = [
            'soci' => [],
            'numeri' => $this->numeriDelFile($file['percorso'], $file['tipo'], $file['mappatura']),
        ];
        $importazione->save();

        return $importazione;
    }

    /**
     * Importa il blocco successivo. Ritorna l'importazione aggiornata e
     * l'import del blocco (null se non c'era nulla da fare: già conclusa).
     *
     * @param  (Closure(Socio): bool)|null  $puoModificare
     * @return array{0: Importazione, 1: SociImport|null}
     */
    public function passo(Importazione $importazione, ?Closure $puoModificare = null): array
    {
        return DB::transaction(function () use ($importazione, $puoModificare): array {
            /** @var Importazione $corrente */
            $corrente = Importazione::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($importazione->getKey());

            if (! $corrente->inCorso()) {
                return [$corrente, null];
            }

            $associazione = Associazione::query()->findOrFail($corrente->associazione_id);
            $stato = $corrente->stato_blocchi ?? [];
            $inizio = hrtime(true);

            $import = (new SociImport($associazione, $this->progressivi, $this->activityLogger, $corrente->mappatura ?? [], puoModificare: $puoModificare))
                ->limitaRighe($corrente->riga_successiva, self::RIGHE_PER_BLOCCO)
                ->riprendi($stato['soci'] ?? [], $stato['numeri'] ?? []);

            Excel::import($import, (string) $corrente->percorso_file, self::DISK, $corrente->formato_file);

            $this->registro->aggiungiBlocco($corrente, [
                'righe_lette' => $import->righeLette,
                'create' => $import->creati,
                'aggiornate' => $import->aggiornati,
                'invariate' => $import->invariati,
                'scartate' => count($import->errori),
                'errori' => $import->errori,
            ], (int) round((hrtime(true) - $inizio) / 1_000_000));

            $corrente->riga_successiva += self::RIGHE_PER_BLOCCO;
            $corrente->stato_blocchi = [
                'soci' => $import->sociToccati,
                'numeri' => $stato['numeri'] ?? [],
                'avvisi' => [...($stato['avvisi'] ?? []), ...$import->avvisi],
            ];

            if ($import->fileFinito()) {
                $this->chiudi($corrente, Importazione::STATO_COMPLETATA);
            } else {
                $corrente->save();
            }

            return [$corrente, $import];
        });
    }

    /**
     * Ferma un import in corso: i blocchi già fatti restano, il file
     * parcheggiato viene cancellato.
     */
    public function interrompi(Importazione $importazione): Importazione
    {
        return DB::transaction(function () use ($importazione): Importazione {
            /** @var Importazione $corrente */
            $corrente = Importazione::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($importazione->getKey());

            if ($corrente->inCorso()) {
                $this->chiudi($corrente, Importazione::STATO_INTERROTTA);
            }

            return $corrente;
        });
    }

    /**
     * Interrompe gli import in corso fermi da più di ORE_ABBANDONO ore, così
     * i file con i dati personali non restano su disco. Ritorna quanti.
     */
    public function chiudiAbbandonate(): int
    {
        $chiuse = 0;

        Importazione::query()->withoutGlobalScopes()
            ->where('stato', Importazione::STATO_IN_CORSO)
            ->where('updated_at', '<', now()->subHours(self::ORE_ABBANDONO))
            ->each(function (Importazione $importazione) use (&$chiuse): void {
                $this->interrompi($importazione);
                $chiuse++;
            });

        return $chiuse;
    }

    /**
     * Dello stato fra i blocchi restano solo gli avvisi sul codice fiscale,
     * per il resoconto nel dettaglio dell'importazione.
     */
    private function chiudi(Importazione $importazione, string $stato): void
    {
        $avvisi = $importazione->avvisi();
        $importazione->stato = $stato;
        $importazione->stato_blocchi = $avvisi === [] ? null : ['avvisi' => $avvisi];
        $importazione->eliminaFile();
        $importazione->save();
    }

    /**
     * Righe del primo foglio, intestazione compresa, per la barra di
     * avanzamento (PhpSpreadsheet le conta senza caricare le celle). Solo
     * una stima: la fine del file la decide il blocco dopo il quale non ci
     * sono più celle piene (SociImport::fileFinito()).
     */
    private function contaRighe(string $percorso, string $tipo): ?int
    {
        try {
            $info = IOFactory::createReader($tipo)->listWorksheetInfo(Storage::disk(self::DISK)->path($percorso));

            return isset($info[0]['totalRows']) ? (int) $info[0]['totalRows'] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Numeri socio scritti nel file (minuscoli), dalla sola colonna mappata
     * sul numero socio: la numerazione automatica li salta in ogni blocco.
     *
     * @param  array<int, string|null>  $mappatura
     * @return array<string, true>
     */
    private function numeriDelFile(string $percorso, string $tipo, array $mappatura): array
    {
        $indice = array_search('numero_socio', $mappatura, true);

        if (! is_int($indice)) {
            return [];
        }

        $numeri = [];
        $righe = Excel::toArray(new ColonnaSociImport($indice), $percorso, self::DISK, $tipo)[0] ?? [];

        foreach ($righe as $riga) {
            $numero = trim(CellaSicura::ripristina(trim((string) ($riga[$indice] ?? ''))));

            if ($numero !== '') {
                $numeri[mb_strtolower($numero)] = true;
            }
        }

        return $numeri;
    }
}

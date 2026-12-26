<?php

namespace App\Services\AnagraficaPro;

use App\Imports\AnagraficaPro\RigheAggiornamentoImport;
use App\Imports\SociImport;
use App\Models\Associazione;
use App\Models\Socio;
use App\Services\Soci\AbbinamentoSocio;
use App\Services\Soci\CodiceFiscaleDecoder;
use App\Services\Soci\SocioActivityLogger;
use App\Support\CellaSicura;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Import Excel di AGGIORNAMENTO soci (f.25 PIANO-VITA-SOCIALE):
 * match per numero socio o email, calcolo del diff campo per campo
 * (anteprima) e applicazione delle sole modifiche confermate.
 *
 * Intestazioni riconosciute (heading row, slug): numero_socio, email,
 * nome, cognome, telefono, codice_fiscale, data_nascita, indirizzo,
 * citta, provincia, cap, stato, note. Le celle VUOTE vengono ignorate
 * (mai svuotare un campo esistente).
 *
 * Issue #59: dopo la normalizzazione, il codice fiscale (del file o già
 * salvato) compila data, sesso e luogo di nascita solo dove sia il file sia
 * il socio non hanno nulla; i dati del file che non coincidono con il codice
 * diventano avvisi di riga nell'anteprima.
 */
class ImportAggiornamentoService
{
    /** Campi aggiornabili dal file (etichette per l'anteprima diff). */
    public const CAMPI = [
        'nome' => 'Nome',
        'cognome' => 'Cognome',
        'email' => 'Email',
        'telefono' => 'Telefono',
        'codice_fiscale' => 'Codice Fiscale',
        'data_nascita' => 'Data di Nascita',
        'sesso' => 'Sesso',
        'luogo_nascita' => 'Luogo di Nascita',
        'provincia_nascita' => 'Provincia di Nascita',
        'codice_catastale_nascita' => 'Codice catastale di nascita',
        'indirizzo' => 'Indirizzo',
        'citta' => 'Città',
        'provincia' => 'Provincia',
        'cap' => 'CAP',
        'stato' => 'Stato',
        'note' => 'Note',
    ];

    /**
     * Ordine di abbinamento di questo import: il file nasce dall'export,
     * che ha sempre il numero socio; l'email è il ripiego. Il codice
     * fiscale non è una chiave qui perché è un campo aggiornabile.
     */
    public const ORDINE_ABBINAMENTO = [
        AbbinamentoSocio::CHIAVE_NUMERO_SOCIO,
        AbbinamentoSocio::CHIAVE_EMAIL,
    ];

    public function __construct(
        private readonly SocioActivityLogger $activityLogger,
        private readonly AbbinamentoSocio $abbinamento,
        private readonly CodiceFiscaleDecoder $decoder = new CodiceFiscaleDecoder,
    ) {}

    /**
     * Anteprima diff: nessuna scrittura sul database.
     *
     * @return array{
     *     modifiche: list<array{riga: int, socio_id: string, numero_socio: ?string, nome_completo: string, match: string, campi: array<string, array{da: mixed, a: mixed}>}>,
     *     invariati: int,
     *     non_trovati: list<array{riga: int, identificativo: string, celle: list<string>}>,
     *     errori: list<array{riga: int, errori: list<string>, campi: array<string, list<string>>, valori: array<string, string>, celle: list<string>}>,
     *     intestazioni: list<string>,
     *     righe_lette: int,
     *     avvisi: list<array{riga: int, avvisi: list<string>}>
     * }
     */
    public function anteprima(Associazione $associazione, string $percorsoAssoluto): array
    {
        $righe = $this->leggiRighe($percorsoAssoluto);

        $modifiche = [];
        $nonTrovati = [];
        $errori = [];
        $avvisi = [];
        $invariati = 0;

        foreach ($righe as $indice => $riga) {
            $numeroRiga = $indice + 2; // +1 heading row, +1 base 1
            $dati = $this->normalizza($riga);
            $celle = array_values(array_map(fn ($cella) => trim((string) $cella), collect($riga)->all()));

            if (blank($dati['numero_socio']) && blank($dati['email'])) {
                $errori[] = $this->errore($numeroRiga, ['_riga' => ['Riga senza numero socio né email: impossibile abbinarla a un socio.']], [], $celle);

                continue;
            }

            $abbinato = $this->abbinamento->trova($associazione->id, $dati, self::ORDINE_ABBINAMENTO);
            $socio = $abbinato['socio'];
            $match = (string) $abbinato['chiave'];

            if ($abbinato['conflitti'] !== []) {
                $altro = reset($abbinato['conflitti']);
                $errori[] = $this->errore($numeroRiga, ['_riga' => [
                    "Numero socio ed email indicano soci diversi ({$socio->nome_completo} e {$altro->nome_completo}): riga non applicata.",
                ]], [], $celle);

                continue;
            }

            // I soci nel cestino non si aggiornano da file: come prima, non trovati
            if ($socio?->trashed()) {
                $socio = null;
            }

            if ($socio === null) {
                $nonTrovati[] = [
                    'riga' => $numeroRiga,
                    'identificativo' => $dati['numero_socio'] ?: $dati['email'],
                    'celle' => $celle,
                ];

                continue;
            }

            $campiValidi = $this->valida($associazione, $socio, $dati, $numeroRiga, $errori, $celle);

            if ($campiValidi === null) {
                continue;
            }

            $codiceFiscale = $campiValidi['codice_fiscale'] ?? $socio->codice_fiscale;
            $incoerenze = $this->decoder->incoerenze($campiValidi, $codiceFiscale);
            if ($incoerenze !== []) {
                $avvisi[] = ['riga' => $numeroRiga, 'avvisi' => $incoerenze];
            }

            $diff = $this->diff($socio, $this->compilaDalCodiceFiscale($socio, $campiValidi, $codiceFiscale));

            if ($diff === []) {
                $invariati++;

                continue;
            }

            $modifiche[] = [
                'riga' => $numeroRiga,
                'socio_id' => $socio->id,
                'numero_socio' => $socio->numero_socio,
                'nome_completo' => $socio->nome_completo,
                'match' => $match,
                'campi' => $diff,
            ];
        }

        return [
            'modifiche' => $modifiche,
            'invariati' => $invariati,
            'non_trovati' => $nonTrovati,
            'errori' => $errori,
            'intestazioni' => array_map('strval', array_keys(collect($righe->first() ?? [])->all())),
            'righe_lette' => $righe->count(),
            'avvisi' => $avvisi,
        ];
    }

    /**
     * Errore di riga nel formato del resoconto: errori è la lista piatta
     * dei messaggi (compatibile con l'anteprima), campi li raggruppa per
     * campo ("_riga" = errore dell'intera riga), valori e celle sono i dati
     * grezzi per lo storico importazioni (#55).
     *
     * @param  array<string, list<string>>  $campi
     * @param  array<string, mixed>  $valori
     * @param  list<string>  $celle
     * @return array{riga: int, errori: list<string>, campi: array<string, list<string>>, valori: array<string, string>, celle: list<string>}
     */
    private function errore(int $numeroRiga, array $campi, array $valori, array $celle): array
    {
        return [
            'riga' => $numeroRiga,
            'errori' => array_merge(...array_values($campi)),
            'campi' => $campi,
            'valori' => array_map(fn ($valore) => (string) $valore, $valori),
            'celle' => $celle,
        ];
    }

    /**
     * Aggiunge i dati di nascita ricavati dal codice fiscale per i soli campi
     * vuoti sia nel file sia nel socio: un valore già salvato non si tocca.
     *
     * @param  array<string, mixed>  $campiValidi
     * @return array<string, mixed>
     */
    private function compilaDalCodiceFiscale(Socio $socio, array $campiValidi, ?string $codiceFiscale): array
    {
        $attuali = [];
        foreach (CodiceFiscaleDecoder::CAMPI as $campo) {
            $attuali[$campo] = $campiValidi[$campo] ?? ($campo === 'data_nascita'
                ? $socio->data_nascita?->toDateString()
                : $socio->{$campo});
        }

        $compilati = $this->decoder->compila($attuali, $codiceFiscale);

        foreach (CodiceFiscaleDecoder::CAMPI as $campo) {
            if (blank($attuali[$campo]) && filled($compilati[$campo] ?? null)) {
                $campiValidi[$campo] = $compilati[$campo];
            }
        }

        return $campiValidi;
    }

    /**
     * Applica le modifiche calcolate dall'anteprima (il file viene riletto:
     * il diff è deterministico a parità di file e stato del database).
     *
     * @return array{aggiornati: int, campi_aggiornati: int, invariati: int, non_trovati: int, errori: int, anteprima: array<string, mixed>}
     */
    public function applica(Associazione $associazione, string $percorsoAssoluto): array
    {
        $anteprima = $this->anteprima($associazione, $percorsoAssoluto);
        $campiAggiornati = 0;

        DB::transaction(function () use ($anteprima, &$campiAggiornati): void {
            foreach ($anteprima['modifiche'] as $modifica) {
                /** @var Socio|null $socio */
                $socio = Socio::query()->withoutGlobalScopes()->find($modifica['socio_id']);

                if ($socio === null) {
                    continue;
                }

                foreach ($modifica['campi'] as $campo => $valori) {
                    $socio->{$campo} = $valori['a'];
                    $campiAggiornati++;
                }

                $socio->save();

                $this->activityLogger->log(
                    $socio,
                    SocioActivityLogger::TIPO_MODIFICA_ANAGRAFICA,
                    'Anagrafica aggiornata da import Excel (riga '.$modifica['riga'].')',
                    ['campi' => array_keys($modifica['campi'])]
                );
            }
        });

        return [
            'aggiornati' => count($anteprima['modifiche']),
            'campi_aggiornati' => $campiAggiornati,
            'invariati' => $anteprima['invariati'],
            'non_trovati' => count($anteprima['non_trovati']),
            'errori' => count($anteprima['errori']),
            'anteprima' => $anteprima,
        ];
    }

    /**
     * Righe del primo foglio indicizzate per intestazione; le colonne senza
     * intestazione restano con chiave numerica.
     *
     * @return Collection<int, Collection<int|string, mixed>>
     */
    private function leggiRighe(string $percorsoAssoluto): Collection
    {
        $fogli = Excel::toCollection(new RigheAggiornamentoImport, $percorsoAssoluto);

        // Un file di errori riscaricato (CellaSicura) ha l'apostrofo anti-formula
        return ($fogli->first() ?? collect())->map(fn ($riga) => collect($riga)->map(
            fn ($cella) => is_string($cella) ? CellaSicura::ripristina($cella) : $cella
        ));
    }

    /**
     * Valida i soli campi PRESENTI nella riga; ritorna NULL (e accoda
     * l'errore) se la riga non è valida.
     *
     * @param  list<array<string, mixed>>  $errori
     * @param  list<string>  $celle
     * @return array<string, mixed>|null
     */
    private function valida(Associazione $associazione, Socio $socio, array $dati, int $numeroRiga, array &$errori, array $celle = []): ?array
    {
        // Solo i campi valorizzati nel file: le celle vuote non toccano nulla
        $presenti = array_filter(
            array_intersect_key($dati, self::CAMPI),
            fn ($valore) => $valore !== null && $valore !== ''
        );

        if ($presenti === []) {
            return [];
        }

        $validator = Validator::make($presenti, [
            'nome' => ['sometimes', 'string', 'max:100'],
            'cognome' => ['sometimes', 'string', 'max:100'],
            'email' => [
                'sometimes', 'email', 'max:255',
                Rule::unique('soci', 'email')->where('associazione_id', $associazione->id)->ignore($socio->id),
            ],
            'telefono' => ['sometimes', 'string', 'max:20'],
            'codice_fiscale' => [
                'sometimes', 'string', 'max:16',
                Rule::unique('soci', 'codice_fiscale')->where('associazione_id', $associazione->id)->ignore($socio->id),
            ],
            'data_nascita' => ['sometimes', 'date'],
            'sesso' => ['sometimes', Rule::in(['M', 'F'])],
            'luogo_nascita' => ['sometimes', 'string', 'max:100'],
            'provincia_nascita' => ['sometimes', 'string', 'size:2'],
            'codice_catastale_nascita' => ['sometimes', 'string', 'size:4'],
            'indirizzo' => ['sometimes', 'string', 'max:255'],
            'citta' => ['sometimes', 'string', 'max:100'],
            'provincia' => ['sometimes', 'string', 'size:2'],
            'cap' => ['sometimes', 'string', 'max:5'],
            'stato' => ['sometimes', Rule::in(Socio::STATI_ASSEGNABILI)],
            'note' => ['sometimes', 'string'],
        ]);

        if ($validator->fails()) {
            $errori[] = $this->errore($numeroRiga, array_map('array_values', $validator->errors()->messages()), $presenti, $celle);

            return null;
        }

        return $validator->validated();
    }

    /**
     * @param  array<string, mixed>  $campiValidi
     * @return array<string, array{da: mixed, a: mixed}>
     */
    private function diff(Socio $socio, array $campiValidi): array
    {
        $diff = [];

        foreach ($campiValidi as $campo => $nuovo) {
            $corrente = $campo === 'data_nascita'
                ? $socio->data_nascita?->toDateString()
                : $socio->{$campo};

            if ((string) $corrente === (string) $nuovo) {
                continue;
            }

            $diff[$campo] = ['da' => $corrente, 'a' => $nuovo];
        }

        return $diff;
    }

    /**
     * @param  Collection<int|string, mixed>|array<int|string, mixed>  $riga  riga indicizzata per intestazione
     * @return array<string, mixed>
     */
    private function normalizza($riga): array
    {
        $row = collect($riga)->toArray();
        $cf = strtoupper(trim((string) ($row['codice_fiscale'] ?? '')));

        return [
            'numero_socio' => trim((string) ($row['numero_socio'] ?? '')) ?: null,
            'nome' => trim((string) ($row['nome'] ?? '')) ?: null,
            'cognome' => trim((string) ($row['cognome'] ?? '')) ?: null,
            'email' => strtolower(trim((string) ($row['email'] ?? ''))) ?: null,
            'telefono' => trim((string) ($row['telefono'] ?? '')) ?: null,
            'codice_fiscale' => $cf === '' ? null : $cf,
            'data_nascita' => $this->parseData($row['data_nascita'] ?? null),
            'sesso' => strtoupper(trim((string) SociImport::colonna($row, ['sesso', 'genere']))) ?: null,
            'luogo_nascita' => trim((string) SociImport::colonna($row, ['luogo_nascita', 'luogo_di_nascita', 'comune_di_nascita', 'comune_nascita', 'nato_a'])) ?: null,
            'provincia_nascita' => strtoupper(trim((string) SociImport::colonna($row, ['provincia_nascita', 'provincia_di_nascita', 'prov_nascita', 'prov_di_nascita']))) ?: null,
            'indirizzo' => trim((string) ($row['indirizzo'] ?? '')) ?: null,
            'citta' => trim((string) ($row['citta'] ?? '')) ?: null,
            'provincia' => strtoupper(trim((string) ($row['provincia'] ?? ''))) ?: null,
            'cap' => trim((string) ($row['cap'] ?? '')) ?: null,
            'stato' => trim((string) ($row['stato'] ?? '')) ?: null,
            'note' => trim((string) ($row['note'] ?? '')) ?: null,
        ];
    }

    private function parseData(mixed $valore): ?string
    {
        if (blank($valore)) {
            return null;
        }

        try {
            if (is_numeric($valore)) {
                return ExcelDate::excelToDateTimeObject((float) $valore)->format('Y-m-d');
            }

            $valore = trim((string) $valore);

            if (preg_match('#^\d{1,2}/\d{1,2}/\d{4}$#', $valore)) {
                return Carbon::createFromFormat('d/m/Y', $valore)->format('Y-m-d');
            }

            return Carbon::parse($valore)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}

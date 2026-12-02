<?php

namespace App\Imports;

use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\Socio;
use App\Models\ValoreCampoPersonalizzato;
use App\Services\Soci\IntestazioniImportSoci;
use App\Services\Soci\NumeroProgressivoService;
use App\Services\Soci\SocioActivityLogger;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStartRow;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Import soci da Excel/CSV con validazione riga per riga e report errori
 * (miglioramento 12). Le righe valide vengono importate, quelle invalide
 * vengono saltate e riportate con numero riga e messaggi di errore.
 *
 * Le colonne NON si riconoscono più dal nome: il chiamante passa una
 * mappatura indice colonna => campo, preparata dalla pagina di mappatura
 * (IntestazioniImportSoci::suggerisci + scelta dell'utente). Il campo è
 * uno di IntestazioniImportSoci::CAMPI oppure "cp:<id>" per un campo
 * personalizzato del tenant; le colonne senza campo vengono ignorate.
 * Le righe si leggono per indice dalla riga 2 (la 1 è l'intestazione),
 * solo dal primo foglio; le righe del tutto vuote vengono saltate ma la
 * numerazione resta quella del file.
 */
class SociImport implements ToCollection, WithMultipleSheets, WithStartRow
{
    public int $importati = 0;

    /** @var list<array{riga: int, errori: list<string>}> */
    public array $errori = [];

    /** @var Collection<string, CampoPersonalizzato>|null */
    private ?Collection $campiPersonalizzati = null;

    /**
     * @param  array<int, string|null>  $mappatura  indice colonna (base 0) => campo
     */
    public function __construct(
        private readonly Associazione $associazione,
        private readonly NumeroProgressivoService $progressivi,
        private readonly SocioActivityLogger $activityLogger,
        private readonly array $mappatura,
    ) {}

    /**
     * Solo il primo foglio: gli altri fogli di un xlsx non sono soci.
     *
     * @return array<int, self>
     */
    public function sheets(): array
    {
        return [0 => $this];
    }

    public function startRow(): int
    {
        return 2;
    }

    public function collection(Collection $rows): void
    {
        DB::transaction(function () use ($rows): void {
            $prossimoNumero = (int) $this->progressivi->prossimoNumeroSocio($this->associazione->id);

            foreach ($rows as $indice => $row) {
                $numeroRiga = $indice + $this->startRow();
                $celle = $row instanceof Collection ? $row->all() : (array) $row;

                if ($this->rigaVuota($celle)) {
                    continue;
                }

                [$dati, $personalizzati] = $this->normalizza($this->applicaMappatura($celle));

                $validator = Validator::make($dati, $this->regole(), [], [
                    'nome' => 'Nome',
                    'cognome' => 'Cognome',
                    'email' => 'Email',
                    'codice_fiscale' => 'Codice Fiscale',
                ]);

                if ($validator->fails()) {
                    $this->errori[] = [
                        'riga' => $numeroRiga,
                        'errori' => $validator->errors()->all(),
                    ];

                    continue;
                }

                $valido = $validator->validated();

                if (blank($valido['numero_socio'] ?? null)) {
                    $valido['numero_socio'] = str_pad((string) $prossimoNumero, 3, '0', STR_PAD_LEFT);
                    $prossimoNumero++;
                }

                $socio = new Socio($valido + [
                    'data_iscrizione' => $valido['data_iscrizione'] ?? now()->toDateString(),
                    'stato' => $valido['stato'] ?? Socio::STATO_ATTIVO,
                ]);
                $socio->associazione_id = $this->associazione->id;
                $socio->save();

                $this->salvaCampiPersonalizzati($socio, $personalizzati);

                $this->activityLogger->log(
                    $socio,
                    SocioActivityLogger::TIPO_ISCRIZIONE,
                    "Socio importato da file con n. {$socio->numero_socio}"
                );

                $this->importati++;
            }
        });
    }

    /**
     * Celle della riga (per indice) => campi della mappatura.
     *
     * @param  array<int, mixed>  $celle
     * @return array<string, mixed>
     */
    private function applicaMappatura(array $celle): array
    {
        $row = [];

        foreach ($this->mappatura as $indice => $campo) {
            if ($campo === null || $campo === '') {
                continue;
            }

            $row[$campo] = $celle[$indice] ?? null;
        }

        return $row;
    }

    /**
     * @param  array<int, mixed>  $celle
     */
    private function rigaVuota(array $celle): bool
    {
        foreach ($celle as $cella) {
            if (trim((string) $cella) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{0: array<string, mixed>, 1: array<string, string>} [dati standard, campo_id => valore]
     */
    private function normalizza(array $row): array
    {
        $cf = strtoupper(trim((string) ($row['codice_fiscale'] ?? '')));

        $dati = [
            'nome' => trim((string) ($row['nome'] ?? '')),
            'cognome' => trim((string) ($row['cognome'] ?? '')),
            'email' => strtolower(trim((string) ($row['email'] ?? ''))),
            'codice_fiscale' => $cf === '' ? null : $cf,
            'telefono' => trim((string) ($row['telefono'] ?? '')) ?: null,
            'data_nascita' => $this->parseData($row['data_nascita'] ?? null),
            'data_iscrizione' => $this->parseData($row['data_iscrizione'] ?? null) ?? now()->toDateString(),
            'stato' => trim((string) ($row['stato'] ?? '')) ?: Socio::STATO_ATTIVO,
            'numero_socio' => trim((string) ($row['numero_socio'] ?? '')) ?: null,
            'indirizzo' => trim((string) ($row['indirizzo'] ?? '')) ?: null,
            'citta' => trim((string) ($row['citta'] ?? '')) ?: null,
            'provincia' => strtoupper(trim((string) ($row['provincia'] ?? ''))) ?: null,
            'cap' => trim((string) ($row['cap'] ?? '')) ?: null,
            'note' => trim((string) ($row['note'] ?? '')) ?: null,
            'privacy_consenso' => false,
        ];

        $personalizzati = [];
        $campi = $this->campiPersonalizzati();

        foreach ($row as $chiave => $valore) {
            if (! str_starts_with($chiave, IntestazioniImportSoci::PREFISSO_CAMPO_PERSONALIZZATO)) {
                continue;
            }

            $campo = $campi->get(substr($chiave, strlen(IntestazioniImportSoci::PREFISSO_CAMPO_PERSONALIZZATO)));
            $valore = $campo === null ? null : $this->valoreCampoPersonalizzato($campo, $valore);

            if ($valore !== null) {
                $personalizzati[$campo->id] = $valore;
            }
        }

        return [$dati, $personalizzati];
    }

    private function valoreCampoPersonalizzato(CampoPersonalizzato $campo, mixed $valore): ?string
    {
        $testo = trim((string) $valore);

        if ($testo === '') {
            return null;
        }

        return match ($campo->tipo_campo) {
            'checkbox' => in_array(mb_strtolower($testo), ['1', 'si', 'sì', 'x', 'true', 'yes', 'vero'], true) ? '1' : '0',
            'date' => $this->parseData($valore) ?? $testo,
            default => mb_substr($testo, 0, 65535),
        };
    }

    /**
     * @param  array<string, string>  $valori  campo_id => valore
     */
    private function salvaCampiPersonalizzati(Socio $socio, array $valori): void
    {
        foreach ($valori as $campoId => $valore) {
            ValoreCampoPersonalizzato::updateOrCreate(
                ['socio_id' => $socio->id, 'campo_id' => $campoId],
                ['valore' => $valore]
            );
        }
    }

    /**
     * Campi personalizzati del tenant dell'import, per id.
     *
     * @return Collection<string, CampoPersonalizzato>
     */
    private function campiPersonalizzati(): Collection
    {
        return $this->campiPersonalizzati ??= CampoPersonalizzato::allTenants()
            ->where('associazione_id', $this->associazione->id)
            ->get()
            ->keyBy('id');
    }

    /**
     * @return array<string, mixed>
     */
    private function regole(): array
    {
        $assocId = $this->associazione->id;

        return [
            'nome' => ['required', 'string', 'max:100'],
            'cognome' => ['required', 'string', 'max:100'],
            'email' => [
                'required', 'email', 'max:255',
                Rule::unique('soci', 'email')->where('associazione_id', $assocId),
            ],
            'codice_fiscale' => [
                'nullable', 'string', 'max:16', 'codice_fiscale',
                Rule::unique('soci', 'codice_fiscale')->where('associazione_id', $assocId),
            ],
            'telefono' => ['nullable', 'string', 'max:20'],
            'data_nascita' => ['nullable', 'date'],
            'data_iscrizione' => ['nullable', 'date'],
            'stato' => ['nullable', Rule::in(Socio::STATI)],
            'numero_socio' => [
                'nullable', 'string', 'max:50',
                Rule::unique('soci', 'numero_socio')->where('associazione_id', $assocId),
            ],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'citta' => ['nullable', 'string', 'max:100'],
            'provincia' => ['nullable', 'string', 'size:2'],
            'cap' => ['nullable', 'string', 'max:5'],
            'note' => ['nullable', 'string'],
            'privacy_consenso' => ['boolean'],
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

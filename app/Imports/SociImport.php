<?php

namespace App\Imports;

use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\Socio;
use App\Models\ValoreCampoPersonalizzato;
use App\Services\Soci\AbbinamentoSocio;
use App\Services\Soci\CodiceFiscaleDecoder;
use App\Services\Soci\IntestazioniImportSoci;
use App\Services\Soci\NumeroProgressivoService;
use App\Services\Soci\SocioActivityLogger;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithLimit;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithReadFilter;
use Maatwebsite\Excel\Concerns\WithStartRow;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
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
 *
 * Import idempotente (#56): ogni riga viene abbinata a un socio esistente
 * (AbbinamentoSocio: codice fiscale, poi email, poi numero socio). Se c'è,
 * si aggiornano solo i campi NON vuoti della riga e solo se cambiano; i
 * default di data di iscrizione e stato valgono solo per i soci nuovi.
 * Una riga che porta a due soci diversi, a un socio nel cestino o (per
 * email/numero socio) a una persona con nome e cognome diversi viene
 * scartata con un messaggio chiaro. Reimportare lo stesso file non crea
 * doppioni e non cambia nulla.
 *
 * valuta() è il passo di sola lettura (anteprima): per ogni riga calcola
 * valori normalizzati, errori per cella e azione (crea/aggiorna/invariato/
 * scarta), controllando anche i doppioni interni al file. collection()
 * riusa valuta(), così anteprima e import reale dicono la stessa cosa.
 *
 * A blocchi (#57): limitaRighe() fa leggere solo un intervallo di righe
 * (filtro di lettura, la memoria dipende dal blocco e non dal file) e
 * riprendi() passa lo stato dei blocchi precedenti: i soci già toccati
 * (una riga successiva sullo stesso socio è un doppione del file, come in
 * un import unico) e i numeri socio scritti nel file, che la numerazione
 * automatica deve saltare anche se arrivano in un blocco successivo.
 *
 * Codice fiscale (#59): dal codice fiscale si compilano data, sesso e luogo
 * di nascita lasciati vuoti (per un socio esistente solo quelli ancora vuoti
 * anche sul socio, così il reimport resta idempotente); i dati del file che
 * non coincidono producono un avviso di riga, non bloccante (avvisi).
 *
 * @phpstan-type RigaValutata array{riga: int, azione: string, socio_id: string|null, valori: array<string, mixed>, modifiche: array<string, array{da: mixed, a: mixed}>, personalizzati: array<string, string>, grezzi: array<string, string>, celle: list<string>, errori: array<string, list<string>>, avvisi: list<string>}
 */
class SociImport implements ToCollection, WithLimit, WithMultipleSheets, WithReadFilter, WithStartRow
{
    public const AZIONE_CREA = 'crea';

    public const AZIONE_AGGIORNA = 'aggiorna';

    public const AZIONE_INVARIATO = 'invariato';

    public const AZIONE_SCARTA = 'scarta';

    public const AZIONI = [self::AZIONE_CREA, self::AZIONE_AGGIORNA, self::AZIONE_INVARIATO, self::AZIONE_SCARTA];

    /** Chiave degli errori che riguardano l'intera riga. */
    public const RIGA_INTERA = '_riga';

    /** Campi che non possono ripetersi né nel file né nell'associazione. */
    private const CAMPI_UNIVOCI = [
        'email' => 'Email',
        'codice_fiscale' => 'Codice fiscale',
        'numero_socio' => 'Numero socio',
    ];

    private const ETICHETTE_CHIAVI = [
        AbbinamentoSocio::CHIAVE_CODICE_FISCALE => 'il codice fiscale',
        AbbinamentoSocio::CHIAVE_EMAIL => "l'email",
        AbbinamentoSocio::CHIAVE_NUMERO_SOCIO => 'il numero socio',
    ];

    public int $creati = 0;

    public int $aggiornati = 0;

    public int $invariati = 0;

    /** Righe non vuote lette dal file nell'ultimo import. */
    public int $righeLette = 0;

    /**
     * Righe scartate. errori resta la lista piatta dei messaggi (report in
     * sessione); campi li raggruppa per campo, valori sono le celle grezze
     * per campo e celle la riga grezza nell'ordine del file (storico #55).
     *
     * @var list<array{riga: int, errori: list<string>, campi: array<string, list<string>>, valori: array<string, string>, celle: list<string>}>
     */
    public array $errori = [];

    /** @var list<array{riga: int, avvisi: list<string>}> */
    public array $avvisi = [];

    /**
     * Filtro di lettura dell'ultimo import a blocchi: sa se dopo il blocco
     * il file ha ancora righe piene.
     */
    private ?FiltroRighe $filtro = null;

    /** @var array<string, true> numeri socio scritti nel file, per la numerazione automatica */
    private array $numeriDelFile = [];

    /** Numeri del file già noti (riprendi): non si ricalcolano dal blocco. */
    private bool $numeriNoti = false;

    /**
     * Soci creati, aggiornati o lasciati invariati dall'import, con la riga
     * del file: socio_id => riga. Fra un blocco e l'altro passa da riprendi().
     *
     * @var array<string, int>
     */
    public array $sociToccati = [];

    /** Prima riga del file da leggere (la 1 è l'intestazione). */
    private int $primaRiga = 2;

    /** Righe da leggere da primaRiga; null = fino alla fine del file. */
    private ?int $limite = null;

    /** @var Collection<string, CampoPersonalizzato>|null */
    private ?Collection $campiPersonalizzati = null;

    private readonly AbbinamentoSocio $abbinamento;

    /**
     * Chi importa può modificare questo socio esistente? null = sì. Creare
     * soci (soci.create) non basta per cambiarne l'anagrafica: le righe che
     * aggiornerebbero un socio senza il permesso vengono scartate.
     *
     * @var (Closure(Socio): bool)|null
     */
    private readonly ?Closure $puoModificare;

    /**
     * @param  array<int, string|null>  $mappatura  indice colonna (base 0) => campo
     */
    public function __construct(
        private readonly Associazione $associazione,
        private readonly NumeroProgressivoService $progressivi,
        private readonly SocioActivityLogger $activityLogger,
        private readonly array $mappatura,
        ?AbbinamentoSocio $abbinamento = null,
        ?Closure $puoModificare = null,
        private readonly CodiceFiscaleDecoder $decoder = new CodiceFiscaleDecoder,
    ) {
        $this->abbinamento = $abbinamento ?? new AbbinamentoSocio;
        $this->puoModificare = $puoModificare;
    }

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
        return $this->primaRiga;
    }

    /**
     * Con WithLimit di maatwebsite un limite oltre la fine del file vuol
     * dire "tutto": PHP_INT_MAX quando non c'è limite.
     */
    public function limit(): int
    {
        return $this->limite ?? PHP_INT_MAX;
    }

    public function readFilter(): IReadFilter
    {
        return $this->filtro = new FiltroRighe(
            $this->primaRiga,
            $this->limite === null ? null : $this->primaRiga + $this->limite - 1,
        );
    }

    /**
     * Il blocco chiesto con limitaRighe() arriva alla fine del file? Sì se
     * dopo il blocco non c'è più nessuna cella piena: le righe vuote in
     * fondo al blocco non bastano a dirlo, quelle dopo sì.
     */
    public function fileFinito(): bool
    {
        return $this->limite === null || ! ($this->filtro?->contenutoOltre() ?? false);
    }

    /**
     * Legge solo le righe da $primaRiga (numero di riga del file) per
     * $limite righe; null = fino alla fine.
     */
    public function limitaRighe(int $primaRiga, ?int $limite): static
    {
        $this->primaRiga = max(2, $primaRiga);
        $this->limite = $limite;

        return $this;
    }

    /**
     * Stato dei blocchi precedenti dello stesso import.
     *
     * @param  array<string, int>  $sociToccati  socio_id => riga
     * @param  array<string, true>|null  $numeriDelFile  numeri socio scritti nel file (minuscoli); null = calcolati dal blocco
     */
    public function riprendi(array $sociToccati, ?array $numeriDelFile): static
    {
        $this->sociToccati = $sociToccati;

        if ($numeriDelFile !== null) {
            $this->numeriDelFile = $numeriDelFile;
            $this->numeriNoti = true;
        }

        return $this;
    }

    /**
     * Valutazione di tutte le righe, senza scrivere nulla: per ogni riga
     * l'azione che l'import eseguirebbe.
     *
     * @param  Collection<int, mixed>  $rows  righe lette dalla riga startRow()
     * @return list<RigaValutata>
     */
    public function valuta(Collection $rows): array
    {
        $risultati = [];
        /** @var array<string, array<string, int>> $visti campo => valore => riga della prima occorrenza */
        $visti = array_fill_keys(array_keys(self::CAMPI_UNIVOCI), []);
        /** @var array<string, int> $sociVisti socio_id => riga che lo modifica (blocchi precedenti compresi) */
        $sociVisti = $this->sociToccati;

        foreach ($rows as $indice => $row) {
            $numeroRiga = $indice + $this->startRow();
            $celle = $row instanceof Collection ? $row->all() : (array) $row;

            if ($this->rigaVuota($celle)) {
                continue;
            }

            // Un file di errori riscaricato (CellaSicura) ha l'apostrofo anti-formula
            $celle = array_map(fn ($cella) => is_string($cella) ? CellaSicura::ripristina($cella) : $cella, $celle);
            $grezzi = $this->applicaMappatura($celle);
            [$dati, $personalizzati] = $this->normalizza($grezzi);

            $abbinato = $this->abbinamento->trova($this->associazione->id, $dati);
            /** @var Socio|null $socio */
            $socio = $abbinato['socio'];

            // Codice fiscale (#59): avvisi sui dati diversi e vuoti compilati
            $avvisi = $this->decoder->incoerenze($dati);
            $dati = $this->compilaDalCodiceFiscale($dati, $socio);

            $esito = $socio === null
                ? $this->valutaCreazione($dati)
                : $this->valutaAggiornamento($socio, (string) $abbinato['chiave'], $abbinato['conflitti'], $dati, $personalizzati);

            $errori = $esito['errori'];

            if ($socio !== null && $errori === [] && isset($sociVisti[$socio->id])) {
                $errori[self::RIGA_INTERA] = ["Riga ripetuta nel file: riguarda lo stesso socio della riga {$sociVisti[$socio->id]}."];
            }

            // Doppioni interni al file: vince la prima riga che non viene scartata
            foreach (self::CAMPI_UNIVOCI as $campo => $etichetta) {
                $valore = $dati[$campo] ?? null;
                $primaRiga = blank($valore) ? null : ($visti[$campo][mb_strtolower((string) $valore)] ?? null);

                if ($primaRiga !== null && $errori === []) {
                    $errori[$campo] = ["{$etichetta} ripetuto nel file: è già alla riga {$primaRiga}."];
                }
            }

            $azione = $errori === [] ? $esito['azione'] : self::AZIONE_SCARTA;

            if ($azione !== self::AZIONE_SCARTA) {
                foreach (array_keys(self::CAMPI_UNIVOCI) as $campo) {
                    if (filled($dati[$campo] ?? null)) {
                        $visti[$campo][mb_strtolower((string) $dati[$campo])] = $numeroRiga;
                    }
                }

                if ($socio !== null) {
                    $sociVisti[$socio->id] = $numeroRiga;
                }
            }

            $risultati[] = [
                'riga' => $numeroRiga,
                'azione' => $azione,
                'socio_id' => $socio?->id,
                'valori' => $azione === self::AZIONE_SCARTA ? [] : $esito['valori'],
                'modifiche' => $azione === self::AZIONE_SCARTA ? [] : $esito['modifiche'],
                'personalizzati' => $azione === self::AZIONE_SCARTA ? [] : $personalizzati,
                'grezzi' => array_map(fn ($cella) => trim((string) $cella), $grezzi),
                'celle' => array_values(array_map(fn ($cella) => trim((string) $cella), $celle)),
                'errori' => array_map('array_values', $errori),
                'avvisi' => $azione === self::AZIONE_SCARTA ? [] : $avvisi,
            ];
        }

        return $risultati;
    }

    /**
     * Campi ricavabili dal codice fiscale (data, sesso, luogo di nascita)
     * lasciati vuoti nella riga. Per un socio nuovo si compilano tutti; per
     * uno esistente solo quelli vuoti anche sul socio: un dato già salvato
     * non si sovrascrive e reimportare lo stesso file non cambia nulla.
     *
     * @param  array<string, mixed>  $dati
     * @return array<string, mixed>
     */
    private function compilaDalCodiceFiscale(array $dati, ?Socio $socio): array
    {
        $compilati = $this->decoder->compila($dati);

        if ($socio === null) {
            return $compilati;
        }

        foreach (CodiceFiscaleDecoder::CAMPI as $campo) {
            if (blank($dati[$campo] ?? null) && blank($socio->{$campo}) && filled($compilati[$campo] ?? null)) {
                $dati[$campo] = $compilati[$campo];
            }
        }

        return $dati;
    }

    public function collection(Collection $rows): void
    {
        $valutate = $this->valuta($rows);

        DB::transaction(function () use ($valutate): void {
            $prossimoNumero = (int) $this->progressivi->prossimoNumeroSocio($this->associazione->id);
            $this->righeLette = count($valutate);

            if (! $this->numeriNoti) {
                $this->numeriDelFile = $this->numeriDelFile($valutate);
            }

            foreach ($valutate as $riga) {
                switch ($riga['azione']) {
                    case self::AZIONE_SCARTA:
                        $this->errori[] = [
                            'riga' => $riga['riga'],
                            'errori' => array_merge(...array_values($riga['errori'])),
                            'campi' => $riga['errori'],
                            'valori' => $riga['grezzi'],
                            'celle' => $riga['celle'],
                        ];
                        break;

                    case self::AZIONE_INVARIATO:
                        $this->sociToccati[(string) $riga['socio_id']] = $riga['riga'];
                        $this->invariati++;
                        break;

                    case self::AZIONE_AGGIORNA:
                        $this->aggiorna($riga);
                        $this->sociToccati[(string) $riga['socio_id']] = $riga['riga'];
                        $this->aggiornati++;
                        break;

                    default:
                        $socio = $this->crea($riga, $prossimoNumero);
                        $this->sociToccati[$socio->id] = $riga['riga'];
                        $this->creati++;
                }

                // Dati del file diversi da quelli del codice fiscale (#59)
                if ($riga['avvisi'] !== []) {
                    $this->avvisi[] = ['riga' => $riga['riga'], 'avvisi' => $riga['avvisi']];
                }
            }
        });
    }

    /**
     * @param  RigaValutata  $riga
     */
    private function crea(array $riga, int &$prossimoNumero): Socio
    {
        $valido = $riga['valori'];

        if (blank($valido['numero_socio'] ?? null)) {
            $valido['numero_socio'] = $this->numeroLibero($prossimoNumero);
        }

        $socio = new Socio($valido);
        $socio->associazione_id = $this->associazione->id;
        $socio->save();

        $this->salvaCampiPersonalizzati($socio, $riga['personalizzati']);

        $this->activityLogger->log(
            $socio,
            SocioActivityLogger::TIPO_ISCRIZIONE,
            "Socio importato da file con n. {$socio->numero_socio}"
        );

        return $socio;
    }

    /**
     * Numeri socio che le righe del file (create e aggiornamenti) portano
     * esplicitamente: la numerazione automatica li salta.
     *
     * @param  list<RigaValutata>  $valutate
     * @return array<string, true>
     */
    private function numeriDelFile(array $valutate): array
    {
        $numeri = [];

        foreach ($valutate as $riga) {
            $numero = $riga['valori']['numero_socio'] ?? null;

            if (filled($numero) && in_array($riga['azione'], [self::AZIONE_CREA, self::AZIONE_AGGIORNA], true)) {
                $numeri[mb_strtolower((string) $numero)] = true;
            }
        }

        return $numeri;
    }

    /**
     * Primo numero progressivo non usato né da una riga del file né da un
     * socio già salvato (cestino compreso): la valutazione controlla
     * l'unicità solo dei numeri scritti nel file, non di quelli assegnati
     * qui, quindi senza questo controllo la conferma andrebbe contro
     * l'indice unique e annullerebbe l'intero import.
     */
    private function numeroLibero(int &$prossimoNumero): string
    {
        do {
            $numero = str_pad((string) $prossimoNumero, 3, '0', STR_PAD_LEFT);
            $prossimoNumero++;
        } while (
            isset($this->numeriDelFile[mb_strtolower($numero)])
            || Socio::query()->withoutGlobalScopes()
                ->where('associazione_id', $this->associazione->id)
                ->where('numero_socio', $numero)
                ->exists()
        );

        return $numero;
    }

    /**
     * @param  RigaValutata  $riga
     */
    private function aggiorna(array $riga): void
    {
        $socio = Socio::query()->withTrashed()->forAssociazione($this->associazione->id)->findOrFail($riga['socio_id']);
        $campiStandard = [];

        foreach ($riga['modifiche'] as $campo => $valori) {
            if (! str_starts_with($campo, IntestazioniImportSoci::PREFISSO_CAMPO_PERSONALIZZATO)) {
                $socio->{$campo} = $valori['a'];
                $campiStandard[] = $campo;
            }
        }

        if ($campiStandard !== []) {
            $socio->save();
        }

        $this->salvaCampiPersonalizzati($socio, $riga['personalizzati']);

        $this->activityLogger->log(
            $socio,
            SocioActivityLogger::TIPO_MODIFICA_ANAGRAFICA,
            'Anagrafica aggiornata da import file (riga '.$riga['riga'].')',
            ['campi' => array_keys($riga['modifiche'])]
        );
    }

    /**
     * Riga senza socio esistente: si crea, con i default dei soci nuovi.
     *
     * @param  array<string, mixed>  $dati
     * @return array{azione: string, valori: array<string, mixed>, modifiche: array<string, array{da: mixed, a: mixed}>, errori: array<string, list<string>>}
     */
    private function valutaCreazione(array $dati): array
    {
        $dati['data_iscrizione'] ??= OraItaliana::oggi()->toDateString();
        $dati['stato'] ??= Socio::STATO_ATTIVO;
        $dati['privacy_consenso'] = false;

        $validator = Validator::make($dati, $this->regoleCreazione(), [], $this->attributi());

        return [
            'azione' => self::AZIONE_CREA,
            'valori' => $validator->fails() ? [] : $validator->validated(),
            'modifiche' => [],
            'errori' => $validator->fails() ? $validator->errors()->messages() : [],
        ];
    }

    /**
     * Riga abbinata a un socio esistente: solo i campi non vuoti, validati
     * ignorando il socio stesso nei controlli di unicità; azione aggiorna
     * se qualcosa cambia, invariato altrimenti.
     *
     * @param  array<string, Socio>  $conflitti
     * @param  array<string, mixed>  $dati
     * @param  array<string, string>  $personalizzati
     * @return array{azione: string, valori: array<string, mixed>, modifiche: array<string, array{da: mixed, a: mixed}>, errori: array<string, list<string>>}
     */
    private function valutaAggiornamento(Socio $socio, string $chiave, array $conflitti, array $dati, array $personalizzati): array
    {
        $scarta = fn (string $messaggio) => [
            'azione' => self::AZIONE_SCARTA, 'valori' => [], 'modifiche' => [], 'errori' => [self::RIGA_INTERA => [$messaggio]],
        ];

        if ($conflitti !== []) {
            $altraChiave = array_key_first($conflitti);

            return $scarta(sprintf(
                'Socio ambiguo: %s indica %s (n. %s), %s indica %s (n. %s). Correggi la riga.',
                self::ETICHETTE_CHIAVI[$chiave], $socio->nome_completo, $socio->numero_socio,
                self::ETICHETTE_CHIAVI[$altraChiave], $conflitti[$altraChiave]->nome_completo, $conflitti[$altraChiave]->numero_socio,
            ));
        }

        if ($socio->trashed()) {
            return $scarta("Il socio {$socio->nome_completo} (n. {$socio->numero_socio}) è nel cestino: ripristinalo prima di reimportare la riga.");
        }

        // Email o numero socio di una persona con un altro nome: probabilmente
        // un'altra persona, non si rinomina nessuno. Per l'email basta che
        // cambi il nome o il cognome (un indirizzo di famiglia è condiviso da
        // persone con lo stesso cognome); il numero socio arriva dall'export,
        // quindi lì serve che cambino tutti e due (correzione di un refuso).
        // Anche una riga abbinata per email vale come il numero socio se porta
        // lo stesso numero del socio: è l'export reimportato, con l'email
        $confermataDalNumero = filled($dati['numero_socio'] ?? null)
            && trim((string) $dati['numero_socio']) === trim((string) $socio->numero_socio);
        $nomeDiverso = filled($dati['nome'] ?? null) && mb_strtolower((string) $dati['nome']) !== mb_strtolower((string) $socio->nome);
        $cognomeDiverso = filled($dati['cognome'] ?? null) && mb_strtolower((string) $dati['cognome']) !== mb_strtolower((string) $socio->cognome);
        $altraPersona = $chiave === AbbinamentoSocio::CHIAVE_EMAIL && ! $confermataDalNumero
            ? ($nomeDiverso || $cognomeDiverso)
            : ($chiave !== AbbinamentoSocio::CHIAVE_CODICE_FISCALE && $nomeDiverso && $cognomeDiverso);
        if ($altraPersona) {
            return $scarta(sprintf(
                '%s %s è già del socio %s (n. %s): la riga sembra un\'altra persona.',
                ucfirst(self::ETICHETTE_CHIAVI[$chiave]), $dati[$chiave], $socio->nome_completo, $socio->numero_socio,
            ));
        }

        $presenti = array_filter(
            // codice_catastale_nascita non è una colonna: arriva dal codice fiscale
            array_intersect_key($dati, IntestazioniImportSoci::CAMPI + ['codice_catastale_nascita' => true]),
            fn ($valore) => $valore !== null && $valore !== ''
        );

        $validator = Validator::make($presenti, $this->regoleAggiornamento($socio), [], $this->attributi());

        if ($validator->fails()) {
            return ['azione' => self::AZIONE_SCARTA, 'valori' => [], 'modifiche' => [], 'errori' => $validator->errors()->messages()];
        }

        $modifiche = $this->diff($socio, $validator->validated(), $personalizzati);

        if ($modifiche !== [] && $this->puoModificare !== null && ! ($this->puoModificare)($socio)) {
            return $scarta("Non hai il permesso di modificare il socio {$socio->nome_completo} (n. {$socio->numero_socio}): la riga ne cambierebbe i dati.");
        }

        return [
            'azione' => $modifiche === [] ? self::AZIONE_INVARIATO : self::AZIONE_AGGIORNA,
            'valori' => $validator->validated(),
            'modifiche' => $modifiche,
            'errori' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $valori
     * @param  array<string, string>  $personalizzati
     * @return array<string, array{da: mixed, a: mixed}>
     */
    private function diff(Socio $socio, array $valori, array $personalizzati): array
    {
        $diff = [];

        foreach ($valori as $campo => $nuovo) {
            $corrente = $socio->{$campo};
            if ($corrente instanceof \DateTimeInterface) {
                $corrente = $corrente->format('Y-m-d');
            }

            if ((string) $corrente !== (string) $nuovo) {
                $diff[$campo] = ['da' => $corrente, 'a' => $nuovo];
            }
        }

        if ($personalizzati !== []) {
            $attuali = ValoreCampoPersonalizzato::query()
                ->where('socio_id', $socio->id)
                ->whereIn('campo_id', array_keys($personalizzati))
                ->pluck('valore', 'campo_id');

            foreach ($personalizzati as $campoId => $nuovo) {
                if ((string) ($attuali[$campoId] ?? '') !== $nuovo) {
                    $diff[IntestazioniImportSoci::PREFISSO_CAMPO_PERSONALIZZATO.$campoId] = ['da' => $attuali[$campoId] ?? null, 'a' => $nuovo];
                }
            }
        }

        return $diff;
    }

    /**
     * @return array<string, string>
     */
    private function attributi(): array
    {
        return [
            'nome' => 'Nome',
            'cognome' => 'Cognome',
            'email' => 'Email',
            'codice_fiscale' => 'Codice Fiscale',
        ];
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

        // Celle vuote = null: in creazione valgono i default (valutaCreazione),
        // in aggiornamento non toccano il dato esistente
        $dati = [
            'nome' => trim((string) ($row['nome'] ?? '')) ?: null,
            'cognome' => trim((string) ($row['cognome'] ?? '')) ?: null,
            'email' => strtolower(trim((string) ($row['email'] ?? ''))) ?: null,
            'codice_fiscale' => $cf === '' ? null : $cf,
            'telefono' => $this->normalizzaTelefono($row['telefono'] ?? null),
            'data_nascita' => $this->parseData($row['data_nascita'] ?? null),
            'sesso' => strtoupper(trim((string) ($row['sesso'] ?? ''))) ?: null,
            'luogo_nascita' => trim((string) ($row['luogo_nascita'] ?? '')) ?: null,
            'provincia_nascita' => strtoupper(trim((string) ($row['provincia_nascita'] ?? ''))) ?: null,
            'data_iscrizione' => $this->parseData($row['data_iscrizione'] ?? null),
            'stato' => trim((string) ($row['stato'] ?? '')) ?: null,
            'numero_socio' => trim((string) ($row['numero_socio'] ?? '')) ?: null,
            'indirizzo' => trim((string) ($row['indirizzo'] ?? '')) ?: null,
            'citta' => trim((string) ($row['citta'] ?? '')) ?: null,
            'provincia' => strtoupper(trim((string) ($row['provincia'] ?? ''))) ?: null,
            'cap' => trim((string) ($row['cap'] ?? '')) ?: null,
            'note' => trim((string) ($row['note'] ?? '')) ?: null,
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
     * Regole per i soci esistenti: solo i campi presenti nella riga,
     * unicità che ignora il socio stesso.
     *
     * @return array<string, mixed>
     */
    private function regoleAggiornamento(Socio $socio): array
    {
        $regole = [];

        foreach ($this->regoleCreazione($socio->id) as $campo => $lista) {
            if ($campo === 'privacy_consenso') {
                continue;
            }

            $lista = array_values(array_filter($lista, fn ($regola) => ! in_array($regola, ['required', 'nullable'], true)));
            $regole[$campo] = ['sometimes', ...$lista];
        }

        return $regole;
    }

    /**
     * @return array<string, mixed>
     */
    private function regoleCreazione(?string $ignora = null): array
    {
        $assocId = $this->associazione->id;

        return [
            'nome' => ['required', 'string', 'max:100'],
            'cognome' => ['required', 'string', 'max:100'],
            'email' => [
                // Senza email serve un altro dato per riconoscere il socio alla prossima importazione
                'nullable', 'required_without_all:codice_fiscale,numero_socio', 'email', 'max:255',
                Rule::unique('soci', 'email')->where('associazione_id', $assocId)->ignore($ignora),
            ],
            'codice_fiscale' => [
                'nullable', 'string', 'max:16', 'codice_fiscale',
                Rule::unique('soci', 'codice_fiscale')->where('associazione_id', $assocId)->ignore($ignora),
            ],
            'telefono' => ['nullable', 'string', 'max:20'],
            'data_nascita' => ['nullable', 'date'],
            'sesso' => ['nullable', Rule::in(['M', 'F'])],
            'luogo_nascita' => ['nullable', 'string', 'max:100'],
            'provincia_nascita' => ['nullable', 'string', 'size:2'],
            'codice_catastale_nascita' => ['nullable', 'string', 'size:4'],
            'data_iscrizione' => ['nullable', 'date'],
            'stato' => ['nullable', Rule::in(Socio::STATI_ASSEGNABILI)],
            'numero_socio' => [
                'nullable', 'string', 'max:50',
                Rule::unique('soci', 'numero_socio')->where('associazione_id', $assocId)->ignore($ignora),
            ],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'citta' => ['nullable', 'string', 'max:100'],
            'provincia' => ['nullable', 'string', 'size:2'],
            'cap' => ['nullable', 'string', 'max:5'],
            'note' => ['nullable', 'string'],
            'privacy_consenso' => ['boolean'],
        ];
    }

    /**
     * Telefono senza separatori ("333 123.45-67", "(02) 1234") e con il
     * prefisso internazionale 00 scritto come +: lo stesso numero scritto
     * in modi diversi diventa uguale, e rientra nei 20 caratteri.
     */
    private function normalizzaTelefono(mixed $valore): ?string
    {
        $telefono = trim((string) $valore);

        if ($telefono === '') {
            return null;
        }

        $telefono = (string) preg_replace('/[\s.\-\/()]+/u', '', $telefono);

        if (str_starts_with($telefono, '00')) {
            $telefono = '+'.substr($telefono, 2);
        }

        return $telefono;
    }

    /**
     * Primo valore non vuoto tra le intestazioni alternative di una colonna.
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $intestazioni
     */
    public static function colonna(array $row, array $intestazioni): mixed
    {
        foreach ($intestazioni as $intestazione) {
            if (filled($row[$intestazione] ?? null)) {
                return $row[$intestazione];
            }
        }

        return null;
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

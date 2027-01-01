<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiV1Responses;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ApiV1\AuthenticateApiV1;
use App\Http\Requests\ApiV1\Concerns\CorpoJson;
use App\Models\Associazione;
use App\Models\Conto;
use App\Models\RigaBanca;
use App\Models\Utente;
use App\Services\Banca\AbbinamentoBanca;
use App\Services\Banca\LetturaEstrattoConto;
use App\Support\ModalitaAsdAttiva;
use App\Support\NellAssociazione;
use App\Support\OraItaliana;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * REST API v1 — estratto conto della banca (#408): banca:read per i conti,
 * banca:write per importare le righe, banca.abbinamenti:write per abbinarle,
 * che registra incassi e pagamenti. Le causali non escono mai: contengono nomi.
 */
class BancaApiController extends Controller
{
    use ApiV1Responses;
    use CorpoJson;

    private const ABBINARE = 'banca.abbinamenti:write';

    /** Righe in un invio solo: una giornata, o un file intero. */
    private const RIGHE = 2000;

    public function __construct(private readonly AbbinamentoBanca $abbinamento) {}

    /**
     * GET /api/v1/banca — i conti, con quante righe aspettano un abbinamento.
     *
     * @response array{success: bool, banca: array{associazione_id: string, da_verificare: int, conti: list<array{id: string, nome: string, tipo: string, iban: string|null, attivo: bool, da_verificare: int}>}}
     */
    #[QueryParameter('associazione_id', 'Obbligatorio con una credenziale globale', type: 'string')]
    public function index(Request $request): JsonResponse
    {
        $associazione = $this->associazioneScelta($request, $request->query('associazione_id'));
        if ($associazione instanceof JsonResponse) {
            return $associazione;
        }
        $nuove = RigaBanca::allTenants()->where('associazione_id', $associazione->id)->where('stato', RigaBanca::STATO_NUOVA)->toBase()
            ->selectRaw('conto_id, count(*) as totale')->groupBy('conto_id')->get();
        $conti = Conto::allTenants()->withoutGlobalScope('sede')->where('associazione_id', $associazione->id)->where('tipo', '!=', Conto::CASSA)->orderBy('nome')->get();

        return response()->json(['success' => true, 'banca' => [
            'associazione_id' => $associazione->id,
            'da_verificare' => (int) $nuove->sum('totale'),
            'conti' => $conti->map(fn (Conto $c): array => [
                'id' => $c->id, 'nome' => $c->nome, 'tipo' => $c->tipo, 'iban' => $c->iban, 'attivo' => (bool) $c->attivo,
                'da_verificare' => (int) $nuove->where('conto_id', $c->id)->sum('totale'),
            ])->all(),
        ]]);
    }

    /**
     * POST /api/v1/banca/importa — un file (multipart, campo «file») o le righe
     * in JSON. Le righe già importate non si ripetono. Con abbina_sicure serve
     * anche il permesso di abbinare.
     */
    public function importa(Request $request, LetturaEstrattoConto $lettura): JsonResponse
    {
        // Anche se il file manca o supera il limite di PHP: l'errore deve parlare del file
        $caricato = $request->hasFile('file') || str_starts_with((string) $request->header('Content-Type'), 'multipart/form-data');
        $corpo = $this->pulisci($caricato ? $request->except('file') : $this->corpoJson($request));
        $associazione = $this->associazioneScelta($request, $corpo['associazione_id'] ?? null);
        if ($associazione instanceof JsonResponse) {
            return $associazione;
        }
        if ($caricato && is_string($corpo['abbina_sicure'] ?? null)) {
            // In un modulo i valori arrivano come testo
            $corpo['abbina_sicure'] = filter_var($corpo['abbina_sicure'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $corpo['abbina_sicure'];
        }
        $dati = $this->valida(['file' => $request->file('file')] + $corpo, [
            'abbina_sicure' => ['sometimes', 'required', 'boolean'],
            'conto_id' => ['bail', 'nullable', 'uuid', Rule::exists('conti', 'id')->where('associazione_id', $associazione->id)->whereNot('tipo', Conto::CASSA)],
        ] + ($caricato ? ['file' => ['bail', 'required', 'file', 'max:5120', 'extensions:xml,csv,txt,xlsx,xls']] : [
            'nome_file' => ['nullable', 'string', 'max:255'],
            'righe' => ['bail', 'required', 'array', 'list', 'max:'.self::RIGHE],
            'righe.*.data' => ['bail', 'required', 'string', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->addDay()->toDateString()],
            'righe.*.importo' => ['bail', 'required', 'numeric', 'decimal:0,2', 'between:-9999999.99,9999999.99', 'not_in:0,0.0,0.00,-0'],
            'righe.*.descrizione' => ['bail', 'required', 'string', 'max:1000'],
            // Del conto dell'associazione, non di chi paga
            'righe.*.iban_conto' => ['bail', 'nullable', 'string', 'max:42', 'regex:/^[A-Za-z]{2}[0-9]{2}[A-Za-z0-9 ]+$/'],
        ]));
        $abbina = (bool) ($dati['abbina_sicure'] ?? false);
        if ($abbina && ! $this->puoAbbinare($request)) {
            return $this->apiError(403, 'permission_denied', "Per abbina_sicure serve anche il permesso '".self::ABBINARE."'.");
        }
        @set_time_limit(0);

        try {
            $file = $dati['file'] ?? null;
            [$righe, $nome] = $file instanceof UploadedFile
                ? [$lettura->leggi((string) $file->getRealPath(), $file->getClientOriginalExtension()), $file->getClientOriginalName()]
                : [array_map($this->riga(...), $dati['righe']), $dati['nome_file'] ?? 'API'];
            $esito = $this->nell($request, $associazione, fn (?Utente $utente): array => $this->abbinamento
                ->importa($righe, $nome, $utente, isset($dati['conto_id']) ? Conto::query()->findOrFail($dati['conto_id']) : null, sposta: $this->puoAbbinare($request)));
        } catch (InvalidArgumentException $e) {
            return $this->apiError(400, 'invalid_statement', $e->getMessage());
        }

        return response()->json(['success' => true, 'nuove' => $esito['nuove'], 'doppie' => $esito['doppie'], 'spostati' => $esito['spostati']]
            + $this->abbinate($request, $associazione, $abbina));
    }

    /** POST /api/v1/banca/abbina — abbina tutte le righe in sospeso con un solo candidato sicuro; le altre restano a una persona. */
    public function abbina(Request $request): JsonResponse
    {
        $associazione = $this->associazioneScelta($request, $request->input('associazione_id'));
        if ($associazione instanceof JsonResponse) {
            return $associazione;
        }
        @set_time_limit(0);

        return response()->json(['success' => true] + $this->abbinate($request, $associazione, true));
    }

    /** @return array{abbinate: int, da_verificare: int} totali dell'associazione, non del singolo invio */
    private function abbinate(Request $request, Associazione $associazione, bool $abbina): array
    {
        // Letto prima delle transazioni, come per i pagamenti delle quote
        ModalitaAsdAttiva::annoSociale($associazione->id);

        return $this->nell($request, $associazione, function (?Utente $utente) use ($associazione, $abbina): array {
            if ($abbina) {
                $this->abbinamento->preparaCategorie($associazione->id);
            }

            return ['abbinate' => $abbina ? $this->abbinamento->abbinaSicure($utente, automatico: true) : 0,
                'da_verificare' => RigaBanca::query()->where('stato', RigaBanca::STATO_NUOVA)->count()];
        });
    }

    /**
     * @template T
     *
     * @param  \Closure(Utente|null): T  $lavoro
     * @return T
     */
    private function nell(Request $request, Associazione $associazione, \Closure $lavoro): mixed
    {
        $utente = $this->proprietario($request);

        return NellAssociazione::esegui($associazione->id, $utente, fn () => $lavoro($utente));
    }

    /**
     * @param  array{data: string, importo: int|float|string, descrizione: string, iban_conto?: string|null}  $riga
     * @return array{data: string, importo: float, descrizione: string, iban?: string}
     */
    private function riga(array $riga): array
    {
        $iban = strtoupper((string) preg_replace('/\s+/', '', (string) ($riga['iban_conto'] ?? '')));

        return ['data' => $riga['data'], 'importo' => (float) $riga['importo'], 'descrizione' => Str::squish($riga['descrizione'])] + ($iban === '' ? [] : ['iban' => $iban]);
    }

    private function puoAbbinare(Request $request): bool
    {
        $utente = $this->proprietario($request);

        return $this->apiClient($request)->hasPermesso(self::ABBINARE) && ($utente === null || AuthenticateApiV1::proprietarioHaPermesso($utente, self::ABBINARE));
    }

    /** Null con una chiave API, che non è di nessuno in particolare. */
    private function proprietario(Request $request): ?Utente
    {
        $utente = $request->attributes->get('api_utente');

        return $utente instanceof Utente ? $utente : null;
    }
}

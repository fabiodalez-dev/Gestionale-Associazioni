<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApiV1\Concerns\CorpoJson;
use App\Models\Associazione;
use App\Models\AttivitaAdmin;
use App\Models\Evento;
use App\Models\Socio;
use Closure;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** REST API v1 — attività e promemoria della segreteria (permessi attivita:read / attivita:write, #329). */
class AttivitaApiController extends Controller
{
    use CorpoJson;
    use ElencoApi;

    /**
     * GET /api/v1/attivita — lista paginata; filtri stato, assegnatario_id e scadenza.
     *
     * @response array{success: bool, total: int, page: int, limit: int, attivita: list<array{id: string, associazione_id: string, titolo: string, descrizione: string|null, stato: string, scadenza: string|null, assegnatario: array{id: string, nome: string}|null, collegamento: array{tipo: string, id: string, nome: string}|null, completata_at: string|null, created_at: string|null}>}
     */
    #[QueryParameter('stato', 'aperta o completata', type: 'string')]
    #[QueryParameter('assegnatario_id', 'Solo quelle di questa persona', type: 'string')]
    #[QueryParameter('scadenza', 'Solo quelle che scadono in questa data, AAAA-MM-GG', type: 'string')]
    #[QueryParameter('associazione_id', 'Con una credenziale globale: solo questa associazione', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $stato = $this->stato($request, AttivitaAdmin::STATI);
        if ($stato instanceof JsonResponse) {
            return $stato;
        }
        $filtri = Validator::make($request->query(), ['assegnatario_id' => ['nullable', 'uuid'], 'scadenza' => ['nullable', 'date_format:Y-m-d']]);
        if ($filtri->fails()) {
            return $this->apiError(400, 'invalid_filter', $filtri->errors()->first());
        }
        ['assegnatario_id' => $assegnatario, 'scadenza' => $scadenza] = $filtri->validated() + ['assegnatario_id' => null, 'scadenza' => null];

        return $this->elenco($request, 'attivita', $this->query()
            ->when($stato, fn (Builder $q) => $q->where('stato', $stato))
            ->when($assegnatario, fn (Builder $q) => $q->where('assegnatario_id', $assegnatario))
            ->when($scadenza, fn (Builder $q) => $q->whereDate('scadenza', $scadenza)), $this->riga(...));
    }

    /**
     * POST /api/v1/attivita — nuova attività. Con non_duplicare, se ce n'è già
     * una aperta uguale risponde con quella: chi ritenta non ne crea due.
     */
    public function store(Request $request): JsonResponse
    {
        $corpo = $this->pulisci($this->corpoJson($request));
        $associazione = $this->associazioneScelta($request, $corpo['associazione_id'] ?? null);
        if ($associazione instanceof JsonResponse) {
            return $associazione;
        }
        $dati = $this->valida($corpo, ['titolo' => ['required', 'string', 'max:255']] + $this->regole($associazione->id) + [
            'socio_id' => ['nullable', 'uuid', 'prohibits:evento_id', $this->esiste(Socio::allTenants(), $associazione->id)],
            'evento_id' => ['nullable', 'uuid', $this->esiste(Evento::allTenants(), $associazione->id)],
            'non_duplicare' => ['sometimes', 'required', 'boolean'],
        ]);
        $chiave = [
            'associazione_id' => $associazione->id,
            'titolo' => $dati['titolo'],
            'notabile_type' => match (true) {
                isset($dati['socio_id']) => Socio::class,
                isset($dati['evento_id']) => Evento::class,
                default => null,
            },
            'notabile_id' => $dati['socio_id'] ?? $dati['evento_id'] ?? null,
        ];

        $attivita = DB::transaction(function () use ($associazione, $chiave, $dati): AttivitaAdmin {
            if ($dati['non_duplicare'] ?? false) {
                // Due invii insieme: il secondo aspetta e trova la prima
                Associazione::query()->whereKey($associazione->id)->lockForUpdate()->first();
                $aperta = AttivitaAdmin::allTenants()->aperte()->where($chiave)->oldest()->first();
                if ($aperta !== null) {
                    return $aperta;
                }
            }

            return AttivitaAdmin::create($chiave + array_intersect_key($dati, ['descrizione' => 1, 'scadenza' => 1, 'assegnatario_id' => 1]));
        });
        $nuova = $attivita->wasRecentlyCreated;

        return response()->json(['success' => true, 'attivita' => $this->riga($this->query()->findOrFail($attivita->id))], $nuova ? 201 : 200);
    }

    /** PUT /api/v1/attivita/{id} — aggiornamento parziale; con stato si completa o si riapre. */
    public function update(Request $request, string $id): JsonResponse
    {
        $attivita = $this->visibili(AttivitaAdmin::allTenants(), $this->apiClient($request))->whereKey($id)->first();
        if ($attivita === null) {
            return $this->apiError(404, 'not_found', 'Attività non trovata.');
        }
        $dati = $this->valida($this->pulisci($this->corpoJson($request)), [
            'titolo' => ['sometimes', 'required', 'string', 'max:255'],
            'stato' => ['sometimes', 'required', Rule::in(AttivitaAdmin::STATI)],
        ] + $this->regole($attivita->associazione_id, $attivita->assegnatario_id));
        if ($dati === []) {
            return $this->apiError(400, 'no_valid_fields', 'Nessun campo aggiornabile presente nel body.');
        }
        if (isset($dati['stato'])) {
            // Ripetere «completata» non cambia quando è stata completata
            $dati['completata_at'] = $dati['stato'] === AttivitaAdmin::STATO_COMPLETATA ? ($attivita->completata_at ?? now()) : null;
        }
        $attivita->update($dati);

        return response()->json(['success' => true, 'attivita' => $this->riga($this->query()->findOrFail($attivita->id))]);
    }

    /**
     * @param  string|null  $attuale  chi ce l'ha già in carico resta valido, anche se non entra più
     * @return array<string, list<mixed>>
     */
    private function regole(string $associazioneId, ?string $attuale = null): array
    {
        return [
            'descrizione' => ['nullable', 'string', 'max:5000'],
            'scadenza' => ['nullable', 'string', 'date_format:Y-m-d'],
            'assegnatario_id' => ['nullable', 'uuid', function (string $campo, mixed $id, Closure $fail) use ($associazioneId, $attuale): void {
                if ($id !== $attuale && ! AttivitaAdmin::assegnatari($associazioneId)->contains('id', $id)) {
                    $fail('non è un operatore di questa associazione che può vedere le attività.');
                }
            }],
        ];
    }

    /**
     * Con la sede di chi possiede il token: resta lo scope del modello.
     *
     * @param  Builder<Socio>|Builder<Evento>  $query
     */
    private function esiste(Builder $query, string $associazioneId): Closure
    {
        return function (string $campo, mixed $id, Closure $fail) use ($query, $associazioneId): void {
            if (! $query->where('associazione_id', $associazioneId)->whereKey($id)->exists()) {
                $fail('non trovato in questa associazione.');
            }
        };
    }

    /** @return Builder<AttivitaAdmin> */
    private function query(): Builder
    {
        return AttivitaAdmin::allTenants()->with(['assegnatario', 'notabile']);
    }

    /** @return array<string, mixed> */
    private function riga(AttivitaAdmin $attivita): array
    {
        $di = $attivita->notabile;

        return [
            'id' => $attivita->id,
            'associazione_id' => $attivita->associazione_id,
            'titolo' => $attivita->titolo,
            'descrizione' => $attivita->descrizione,
            'stato' => $attivita->stato,
            'scadenza' => $attivita->scadenza?->toDateString(),
            'assegnatario' => $attivita->assegnatario === null ? null : ['id' => $attivita->assegnatario->id, 'nome' => $attivita->assegnatario->nome_completo],
            // Null anche quando è di una sede che chi possiede il token non vede
            'collegamento' => match (true) {
                $di instanceof Socio => ['tipo' => 'socio', 'id' => $di->id, 'nome' => $di->nome_completo],
                $di instanceof Evento => ['tipo' => 'evento', 'id' => $di->id, 'nome' => $di->titolo],
                default => null,
            },
            'completata_at' => $attivita->completata_at?->toIso8601String(),
            'created_at' => $attivita->created_at?->toIso8601String(),
        ];
    }
}

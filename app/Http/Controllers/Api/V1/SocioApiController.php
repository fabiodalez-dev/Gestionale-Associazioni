<?php

namespace App\Http\Controllers\Api\V1;

use App\Data\ApiV1\SocioListItemData;
use App\Http\Controllers\Api\V1\Concerns\ApiV1Responses;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApiV1\UpdateSocioApiRequest;
use App\Models\CampoPersonalizzato;
use App\Models\CategoriaSocio;
use App\Models\Consenso;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tag;
use App\Models\TipoSocio;
use App\Models\Utente;
use App\Models\ValoreCampoPersonalizzato;
use App\Services\Moduli\RegoleCampo;
use App\Services\Soci\SocioActivityLogger;
use App\Services\Soci\SocioService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Activitylog\Support\CauserResolver;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\Exceptions\InvalidFilterQuery;
use Spatie\QueryBuilder\Exceptions\InvalidSortQuery;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * REST API v1 — soci (permessi soci:read / soci:write).
 */
class SocioApiController extends Controller
{
    use ApiV1Responses;

    /**
     * GET /api/v1/soci/search?q={query} — ricerca (min 2 caratteri, max 50 risultati).
     */
    public function search(Request $request): JsonResponse
    {
        $client = $this->apiClient($request);
        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 2) {
            return $this->apiError(400, 'missing_query', 'Parametro q mancante o troppo corto (minimo 2 caratteri).');
        }

        $filtroAssoc = $client->filtroAssociazione($request->query('associazione_id'));
        $like = '%'.$q.'%';

        $soci = Socio::allTenants()
            ->when($client->isGlobale(), fn (Builder $query) => $query->with('associazione:id,nome'))
            ->when($filtroAssoc, fn (Builder $query) => $query->where('soci.associazione_id', $filtroAssoc))
            ->where(fn (Builder $query) => $query
                ->where('cognome', 'like', $like)
                ->orWhere('nome', 'like', $like)
                ->orWhere('numero_socio', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('codice_fiscale', 'like', $like))
            ->orderBy('cognome')
            ->orderBy('nome')
            ->limit(50)
            ->get();

        return response()->json([
            'success' => true,
            'count' => $soci->count(),
            'soci' => $soci
                ->map(fn (Socio $s) => SocioListItemData::fromSocio($s, $client->isGlobale()))
                ->values(),
        ]);
    }

    /** GET /api/v1/soci/schema — gli identificativi da usare nel PUT: tipi, categorie, sedi, tag e campi personalizzati. */
    public function schema(Request $request): JsonResponse
    {
        $associazione = $this->associazioneScelta($request, $request->query('associazione_id'));
        if ($associazione instanceof JsonResponse) {
            return $associazione;
        }
        /** @param  Builder<covariant Model>  $query */
        $elenco = fn (Builder $query, string $nome = 'nome'): array => $query->where('associazione_id', $associazione->id)->orderBy($nome)->get(['id', $nome])->map->only(['id', $nome])->all();

        return response()->json(['success' => true, 'schema' => [
            'stati' => UpdateSocioApiRequest::STATI,
            'tipi_socio' => $elenco(TipoSocio::allTenants()),
            'categorie_socio' => $elenco(CategoriaSocio::allTenants()),
            'sedi' => $elenco(Sede::allTenants()),
            'tags' => $elenco(Tag::allTenants(), 'nome_tag'),
            'campi_personalizzati' => CampoPersonalizzato::allTenants()->where('associazione_id', $associazione->id)->orderBy('ordine')->get()
                ->map(fn (CampoPersonalizzato $c): array => [
                    'id' => $c->id,
                    'nome' => $c->nome_campo,
                    'tipo' => $c->tipo_campo,
                    'opzioni' => $c->tipo_campo === 'select' ? RegoleCampo::opzioni($c->opzioni) : [],
                    'obbligatorio' => $c->obbligatorio && $c->tipo_campo !== 'checkbox',
                ])->all(),
        ]]);
    }

    /**
     * GET /api/v1/soci/{id} — dettaglio con tags e ultime 5 tessere.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $client = $this->apiClient($request);

        if (! $this->isUuidLike($id)) {
            return $this->apiError(400, 'invalid_id', 'ID socio non valido.');
        }

        $socio = $this->findSocio($client->isGlobale(), $client->associazioneId, $id);

        if (! $socio) {
            return $this->apiError(404, 'not_found', 'Socio non trovato.');
        }

        $payload = [
            'id' => $socio->id,
            'numero_socio' => $socio->numero_socio,
            'nome' => $socio->nome,
            'cognome' => $socio->cognome,
            'email' => $socio->email,
            'telefono' => $socio->telefono,
            'data_nascita' => $socio->data_nascita?->format('Y-m-d'),
            'codice_fiscale' => $socio->codice_fiscale,
            'indirizzo' => $socio->indirizzo,
            'citta' => $socio->citta,
            'provincia' => $socio->provincia,
            'cap' => $socio->cap,
            'data_iscrizione' => $socio->data_iscrizione->format('Y-m-d'),
            'stato' => $socio->stato,
            'note' => $socio->note,
            'tipo_socio' => $socio->tipoSocio?->nome,
            'categoria_socio' => $socio->categoriaSocio?->nome,
            'tipo_socio_id' => $socio->tipo_socio_id,
            'categoria_socio_id' => $socio->categoria_socio_id,
            'sede_id' => $socio->sede_id,
            'sede' => $socio->sede?->nome,
            'sesso' => $socio->sesso,
            'luogo_nascita' => $socio->luogo_nascita,
            'provincia_nascita' => $socio->provincia_nascita,
            'tutore_nome' => $socio->tutore_nome,
            'tutore_telefono' => $socio->tutore_telefono,
            'tutore_email' => $socio->tutore_email,
            'tutore_codice_fiscale' => $socio->tutore_codice_fiscale,
            'volontario_attivo' => (bool) $socio->volontario_attivo,
            'email_opt_out' => (bool) $socio->email_opt_out,
            'codice_referral' => $socio->codice_referral,
            'campi_personalizzati' => $socio->valoriCampiPersonalizzati()->with('campo')->get()
                ->filter(fn (ValoreCampoPersonalizzato $v): bool => $v->campo !== null)
                ->sortBy(fn (ValoreCampoPersonalizzato $v): int => (int) $v->campo?->ordine)
                ->map(fn (ValoreCampoPersonalizzato $v): array => ['id' => $v->campo_id, 'nome' => $v->campo?->nome_campo, 'tipo' => $v->campo?->tipo_campo, 'valore' => $v->valore])
                ->values(),
            // Per ogni consenso vale l'ultima risposta
            'consensi' => $socio->consensi()->withoutGlobalScopes()->orderBy('created_at')->get()->keyBy('chiave')
                ->map(fn (Consenso $c): array => ['chiave' => $c->chiave, 'accettato' => (bool) $c->accettato, 'origine' => $c->origine, 'created_at' => $c->created_at?->toIso8601String()])
                ->values(),
            // Fix rispetto al legacy: i tag sono comunque del socio (pivot socio_id),
            // l'isolamento tenant è garantito dalla lookup scopata del socio stesso.
            'tags' => $socio->tags
                ->map(fn ($tag) => ['id' => $tag->id, 'nome_tag' => $tag->nome_tag, 'colore' => $tag->colore])
                ->values(),
            'tessere' => $socio->tessere()
                ->withoutGlobalScope('associazione')
                ->where('associazione_id', $socio->associazione_id)
                ->orderByDesc('anno_validita')
                ->limit(5)
                ->get()
                ->map(fn ($t) => [
                    'id' => $t->id,
                    'numero_tessera' => $t->numero_tessera,
                    'anno_validita' => $t->anno_validita,
                    'data_scadenza' => $t->data_scadenza->format('Y-m-d'),
                    'stato' => $t->stato,
                ])
                ->values(),
        ];

        if ($client->isGlobale()) {
            $payload['associazione_id'] = $socio->associazione_id;
            $payload['associazione_nome'] = $socio->associazione?->nome;
        }

        return response()->json(['success' => true, 'socio' => $payload]);
    }

    /**
     * PUT /api/v1/soci/{id} — aggiornamento parziale (permesso soci:write):
     * ciò che manca nella richiesta resta com'era, tag e caselle compresi.
     */
    public function update(UpdateSocioApiRequest $request, string $id, CauserResolver $causer, SocioActivityLogger $storico, SocioService $soci): JsonResponse
    {
        $client = $this->apiClient($request);

        if (! $this->isUuidLike($id)) {
            return $this->apiError(400, 'invalid_id', 'ID socio non valido.');
        }

        $socio = $request->socio();

        if (! $socio) {
            return $this->apiError(404, 'not_found', 'Socio non trovato.');
        }

        $aggiornamenti = $request->anagrafica();
        $tag = $request->tag();
        $personalizzati = $request->campiPersonalizzati();

        if ($aggiornamenti === [] && $tag === null && $personalizzati === []) {
            return $this->apiError(400, 'no_valid_fields', 'Nessun campo aggiornabile presente nel body.');
        }

        // I campi obbligatori fatti solo di caratteri di controllo superano
        // 'required' ma restano vuoti dopo la pulizia: rifiutati come in validazione
        foreach (['nome', 'cognome', 'email'] as $campo) {
            if (($aggiornamenti[$campo] ?? null) === '') {
                return $this->apiError(400, 'invalid_field', "Valore non valido per il campo '{$campo}': il campo non può essere vuoto.");
            }
        }

        // Come nella scheda: l'email serve a chi entra nell'area soci
        if (array_key_exists('email', $aggiornamenti) && $aggiornamenti['email'] === null && filled($socio->password_hash)) {
            return $this->apiError(400, 'invalid_field', "Valore non valido per il campo 'email': il socio la usa per entrare nell'area soci.");
        }

        if (filled($aggiornamenti['codice_fiscale'] ?? null)
            && Socio::withoutGlobalScopes()->where('associazione_id', $socio->associazione_id)->where('codice_fiscale', $aggiornamenti['codice_fiscale'])->whereKeyNot($socio->id)->exists()) {
            return $this->apiError(409, 'duplicate_codice_fiscale', 'Codice fiscale già presente per un altro socio.');
        }

        try {
            // Con il modello, non con una query: partono registro delle modifiche,
            // webhook, telefono per la ricerca e gli effetti di un cambio di stato
            $autore = $request->attributes->get('api_utente');
            $autore = $autore instanceof Utente ? $autore : null;
            $causer->withCauser($autore, fn () => DB::transaction(function () use ($socio, $aggiornamenti, $tag, $personalizzati, $client, $storico, $soci, $autore): void {
                $socio->fill($aggiornamenti);
                $cambiato = $socio->isDirty();
                $socio->save();
                $cambiato = $soci->salvaCampiPersonalizzati($socio, $personalizzati, soloInviati: true) || $cambiato;
                if ($tag !== null) {
                    $cambiato = array_filter($socio->tags()->sync($tag)) !== [] || $cambiato;
                }
                if ($cambiato) {
                    $storico->log($socio, SocioActivityLogger::TIPO_MODIFICA_ANAGRAFICA, 'L\'anagrafica del socio è stata aggiornata via API'.($client->credenziale === null ? '' : ' ('.$client->credenziale->etichetta().')').'.', autore: $autore);
                }
            }));
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint failed')) {
                return $this->apiError(409, 'duplicate_email', 'Email già presente per un altro socio.');
            }

            Log::error('API v1 — errore aggiornamento socio', ['socio_id' => $socio->id, 'exception' => $e->getMessage()]);

            return $this->apiError(500, 'db_error', 'Errore database. Riprova più tardi.');
        }

        return response()->json(['success' => true, 'message' => 'Socio aggiornato.']);
    }

    /**
     * GET /api/v1/soci — lista paginata.
     *
     * Filtro legacy: stato (whitelist). In aggiunta (miglioramento 24):
     * filter[stato], filter[citta], filter[cognome] e sort (cognome, nome,
     * numero_socio, data_iscrizione).
     */
    public function index(Request $request): JsonResponse
    {
        $client = $this->apiClient($request);
        ['page' => $page, 'limit' => $limit] = $this->paginazione($request);

        $filtroAssoc = $client->filtroAssociazione($request->query('associazione_id'));

        try {
            $query = QueryBuilder::for(
                Socio::allTenants()
                    ->when($filtroAssoc, fn (Builder $q) => $q->where('soci.associazione_id', $filtroAssoc)),
                $request
            )
                ->allowedFilters(...[
                    AllowedFilter::exact('stato'),
                    AllowedFilter::partial('citta'),
                    AllowedFilter::partial('cognome'),
                ])
                ->allowedSorts(...[
                    AllowedSort::field('cognome'),
                    AllowedSort::field('nome'),
                    AllowedSort::field('numero_socio'),
                    AllowedSort::field('data_iscrizione'),
                ])
                ->getEloquentBuilder();
        } catch (InvalidFilterQuery|InvalidSortQuery $e) {
            return $this->apiError(400, 'invalid_filter', $e->getMessage());
        }

        $stato = $request->query('stato');
        if (is_string($stato) && in_array($stato, UpdateSocioApiRequest::STATI, true)) {
            $query->where('stato', $stato);
        }

        $total = (clone $query)->count();

        $soci = $query
            ->when($client->isGlobale(), fn (Builder $q) => $q->with('associazione:id,nome'))
            ->when(! $request->filled('sort'), fn (Builder $q) => $q->orderBy('cognome')->orderBy('nome'))
            ->forPage($page, $limit)
            ->get();

        return response()->json([
            'success' => true,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'soci' => $soci
                ->map(fn (Socio $s) => SocioListItemData::fromSocio($s, $client->isGlobale()))
                ->values(),
        ]);
    }

    private function findSocio(bool $globale, ?string $associazioneId, string $id): ?Socio
    {
        return Socio::allTenants()
            ->where('id', $id)
            ->when(! $globale, fn (Builder $q) => $q->where('associazione_id', $associazioneId))
            ->first();
    }
}

<?php

namespace App\Http\Controllers\Quote;

use App\Http\Controllers\Concerns\AvvisaGiornoChiuso;
use App\Http\Controllers\Concerns\TornaAlleQuote;
use App\Http\Controllers\Controller;
use App\Http\Requests\Quote\StoreQuotaRequest;
use App\Http\Requests\Quote\UpdateQuotaRequest;
use App\Models\Associazione;
use App\Models\Movimento;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\TipoSocio;
use App\Models\Utente;
use App\Services\Quote\AnnulloQuota;
use App\Services\Quote\CalcoloQuota;
use App\Services\Quote\FiltroQuote;
use App\Services\RegistroAttivita\Annota;
use App\Services\Tessere\AnnoSociale;
use App\Services\Verifica\DocumentoVerificaService;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class QuotaController extends Controller
{
    use AuthorizesRequests;
    use AvvisaGiornoChiuso;
    use TornaAlleQuote;

    /**
     * Lista quote con filtro anno (SQL) e filtro stato.
     * Lo stato è calcolato dalle date (la colonna `stato` è inaffidabile, §3 spec):
     * qui il filtro è espresso in SQL sulle stesse regole di Quota::statoCalcolato().
     */
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Quota::class);

        $filtro = FiltroQuote::daRichiesta($request);
        $year = $filtro->anno;

        $oggi = OraItaliana::oggi();

        $quote = $filtro->applica(Quota::query()->senzaCestinati())
            ->with(['socio' => fn ($q) => $q->withTrashed()])
            ->orderByDesc('data_scadenza')
            ->paginate(25)->withQueryString();

        $anni = Quota::query()->senzaCestinati()->distinct()->orderByDesc('anno')->pluck('anno');

        $config = PaymentGatewaySetting::forTenant(session('associazione_id'));
        // Check forte uniformato (§4.6 spec): bottoni mostrati solo se il gateway è davvero operativo
        $hasStripe = $config !== null && $config->isStripeOperational();
        $hasPayPal = $config !== null && $config->isPayPalOperational();

        // KPI dell'anno scelto (anno sociale corrente se il filtro è "Tutti":
        // la stagione sportiva per le ASD a stagione, issue #83)
        $annoSociale = AnnoSociale::delTenant();
        $annoKpi = $filtro->annoScelto() ?? $annoSociale->corrente();
        $base = fn () => Quota::query()->senzaCestinati()->where('anno', $annoKpi);
        $incassato = (float) $base()->whereNotNull('data_pagamento')->sum('importo');
        $incassatoPrecedente = (float) Quota::query()->where('anno', $annoKpi - 1)->whereNotNull('data_pagamento')->sum('importo');
        $kpi = [
            'anno' => $annoKpi,
            'incassato' => $incassato,
            'variazione' => $incassatoPrecedente > 0 ? round(($incassato - $incassatoPrecedente) * 100 / $incassatoPrecedente, 1) : null,
            'da_incassare' => (float) $base()->whereNull('data_pagamento')->sum('importo'),
            'aperte' => $base()->whereNull('data_pagamento')->count(),
            'scadute' => (float) $base()->whereNull('data_pagamento')->whereDate('data_scadenza', '<', $oggi)->sum('importo'),
            'numero_scadute' => $base()->whereNull('data_pagamento')->whereDate('data_scadenza', '<', $oggi)->count(),
            'pagate' => $base()->whereNotNull('data_pagamento')->count(),
            'online' => $base()->whereNotNull('data_pagamento')->whereIn('metodo_pagamento', ['stripe', 'paypal', 'satispay', 'carta'])->count(),
        ];
        $perAnno = fn () => $filtro->senzaStato(Quota::query()->senzaCestinati());
        $conteggiStato = [
            'Tutti' => $perAnno()->count(),
            Quota::STATO_PAGATA => $perAnno()->conStato(Quota::STATO_PAGATA)->count(),
            Quota::STATO_DA_PAGARE => $perAnno()->conStato(Quota::STATO_DA_PAGARE)->count(),
            Quota::STATO_IN_SCADENZA => $perAnno()->conStato(Quota::STATO_IN_SCADENZA)->count(),
            Quota::STATO_SCADUTA => $perAnno()->conStato(Quota::STATO_SCADUTA)->count(),
            Quota::STATO_ANNULLATA => $perAnno()->conStato(Quota::STATO_ANNULLATA)->count(),
        ];

        $associazione = Associazione::query()->find(Quota::currentAssociazioneId());
        $asdAttiva = $associazione !== null && $associazione->asd()->attiva;
        $corsiAttivi = $associazione?->corsi() !== null;

        // Con i corsi: incassato dell'anno diviso per categoria (solo le
        // categorie con incassi), per distinguere quote sociali e attività
        $kpi['per_categoria'] = $corsiAttivi
            ? $base()->whereNotNull('data_pagamento')
                ->selectRaw('categoria, sum(importo) as totale')
                ->groupBy('categoria')
                ->pluck('totale', 'categoria')
                ->map(fn ($totale) => (float) $totale)
                ->sortKeysUsing(fn ($a, $b) => array_search($a, array_keys(Quota::CATEGORIE), true) <=> array_search($b, array_keys(Quota::CATEGORIE), true))
                ->all()
            : [];

        return view('quote.index', [
            'kpi' => $kpi,
            'annoSociale' => $annoSociale,
            'conteggiStato' => $conteggiStato,
            'listino' => TipoSocio::query()->orderBy('nome')->get(['id', 'nome', 'costo_tessera']),
            'costoBase' => $associazione?->costo_tessera,
            'gateway' => $config,
            'quote' => $quote,
            'anni' => $anni,
            'filtro' => $filtro,
            'filtroAnno' => $year,
            'filtroStato' => $filtro->stato,
            'filtroCategoria' => $filtro->categoria,
            'asdAttiva' => $asdAttiva,
            'corsiAttivi' => $corsiAttivi,
            'altreCategorie' => $corsiAttivi || Quota::query()->where('categoria', '!=', Quota::CATEGORIA_ASSOCIATIVA)->exists(),
            'hasStripe' => $hasStripe,
            'hasPayPal' => $hasPayPal,
            'hasSatispay' => $config !== null && $config->isSatispayOperational(),
            'hasOnlineGateway' => $config !== null && $config->hasOperationalGateway(),
        ]);
    }

    /**
     * Export CSV delle quote con gli stessi filtri dell'elenco; con `socio`
     * (scheda del socio) solo le sue. Il socio passa dagli scope di
     * associazione e di sede: uno non raggiungibile dà 404.
     */
    public function export(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', Quota::class);

        $filtro = FiltroQuote::daRichiesta($request);
        $query = $filtro->applica(Quota::query()->senzaCestinati())->with(['socio' => fn ($q) => $q->withTrashed()])
            ->orderBy('anno')->orderBy('data_scadenza')->orderBy('id');
        $socio = null;
        if ($request->has('socio')) {
            $socio = Socio::query()->findOrFail((string) $request->string('socio'));
            $this->authorize('view', $socio);
            $query->where('socio_id', $socio->id);
        }

        $nome = 'quote-'.($socio !== null ? Str::slug($socio->cognome.'-'.$socio->nome).'-' : '')
            .($filtro->annoScelto() !== null ? $filtro->annoScelto().'-' : '').OraItaliana::adesso()->format('Ymd').'.csv';

        Annota::esportazione(Quota::class, 'Elenco delle quote', $query, ['anno' => $filtro->annoScelto(), 'stato' => $filtro->stato !== FiltroQuote::TUTTI, 'categoria' => $filtro->categoria, 'un solo socio' => $socio]);

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel apre correttamente gli accenti
            fputcsv($out, CellaSicura::riga(['Numero socio', 'Cognome', 'Nome', 'Email', 'Tipo', 'Anno', 'Importo', 'Scadenza', 'Stato', 'Data pagamento', 'Metodo']), ';');
            $query->chunk(500, function ($quote) use ($out): void {
                foreach ($quote as $quota) {
                    fputcsv($out, CellaSicura::riga([
                        $quota->socio?->numero_socio,
                        $quota->socio?->cognome,
                        $quota->socio?->nome,
                        $quota->socio?->email,
                        $quota->tipo,
                        $quota->annoScritto(),
                        number_format((float) $quota->importo, 2, ',', ''),
                        $quota->data_scadenza->format('d/m/Y'),
                        $quota->statoCalcolato(),
                        $quota->data_pagamento?->format('d/m/Y'),
                        $quota->metodo_pagamento,
                    ]), ';');
                }
            });
            fclose($out);
        }, $nome, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function store(StoreQuotaRequest $request): RedirectResponse
    {
        $this->authorize('create', Quota::class);

        $quota = Quota::create([
            ...$request->dati(),
            'stato' => Quota::STATO_DA_PAGARE,
        ]);

        return $this->avvisaScadenzaChiusa(
            $this->tornaAlleQuote($quota)->with('success', 'Quota creata.'),
            $quota,
        );
    }

    public function update(UpdateQuotaRequest $request, Quota $quota): RedirectResponse
    {
        $this->authorize('update', $quota);

        $quota->update($request->dati($quota));
        $risposta = $this->tornaAlleQuote($quota)->with('success', 'Quota aggiornata.');

        return $quota->wasChanged('data_scadenza') ? $this->avvisaScadenzaChiusa($risposta, $quota) : $risposta;
    }

    /** Data inserita a mano: resta com'è, con un avviso se cade in un giorno chiuso (#35). */
    private function avvisaScadenzaChiusa(RedirectResponse $risposta, Quota $quota): RedirectResponse
    {
        $sedeId = $quota->socio()->withoutGlobalScopes()->value('sede_id');

        return $this->avvisaSeGiornoChiuso($risposta, $quota->data_scadenza, $sedeId, $quota->associazione_id);
    }

    /** Non più dovuta, ma resta in elenco con il motivo (#404). */
    public function annulla(Request $request, Quota $quota, AnnulloQuota $annullo): RedirectResponse
    {
        $this->authorize('annulla', $quota);
        $dati = $request->validate(['motivo' => ['required', 'string', 'max:255']], attributes: ['motivo' => 'motivo']);
        $errore = $annullo->annulla($quota, $dati['motivo'], $this->utente($request));

        return $errore === null
            ? $this->tornaAlleQuote($quota)->with('success', 'Quota annullata: non è più dovuta. La trovi con il filtro «Annullate».')
            : $this->tornaAlleQuote($quota)->with('error', $errore);
    }

    public function ripristina(string $id, AnnulloQuota $annullo): RedirectResponse
    {
        $quota = Quota::query()->conAnnullate()->findOrFail($id);
        $this->authorize('annulla', $quota);
        $errore = $annullo->ripristina($quota);

        return $errore === null
            ? $this->tornaAlleQuote($quota)->with('success', 'Quota ripristinata: è di nuovo da pagare.')
            : $this->tornaAlleQuote($quota)->with('error', $errore);
    }

    private function utente(Request $request): Utente
    {
        $utente = $request->user();
        abort_unless($utente instanceof Utente, 403);

        return $utente;
    }

    /**
     * Elimina la quota riletta sotto lock (un webhook concorrente può averla
     * appena pagata) insieme al movimento automatico di prima nota.
     */
    public function destroy(Quota $quota): RedirectResponse
    {
        $this->authorize('delete', $quota);

        // Il movimento automatico di prima nota (origine polimorfica, senza FK)
        // segue la quota eliminata: altrimenti resterebbe orfano e, essendo
        // "automatico", non più eliminabile dalla prima nota.
        $blocco = DB::transaction(function () use ($quota): ?string {
            // Riletta sotto lock: un webhook di pagamento concorrente (che
            // blocca la stessa riga) può averla appena segnata pagata online
            $quota = Quota::query()->whereKey($quota->getKey())->lockForUpdate()->first();

            if ($quota === null) {
                // Già eliminata da una richiesta concorrente
                return null;
            }

            // Blocco eliminazione per quote pagate online (tracciabilità contabile, §10.5 spec)
            if (filled($quota->gateway_transaction_id)) {
                return 'Impossibile eliminare una quota pagata online (tracciabilità contabile).';
            }
            if (CalcoloQuota::addebitoInCorso($quota)) {
                return 'La quota ha un addebito SEPA in corso: aspetta l\'esito della banca.';
            }

            Movimento::query()
                ->withoutGlobalScopes()
                ->where('associazione_id', $quota->associazione_id)
                ->where('origine_type', $quota->getMorphClass())
                ->where('origine_id', $quota->getKey())
                ->get()
                ->each(fn (Movimento $movimento) => $movimento->delete());

            // La ricevuta va via per cascade, senza eventi Eloquent: il suo
            // codice di verifica (#77) si annulla qui, così risulta
            // "annullato" e non "non trovato"
            app(DocumentoVerificaService::class)->annullaPerQuota($quota);

            $quota->delete();

            return null;
        });

        if ($blocco !== null) {
            return $this->tornaAlleQuote($quota)->with('error', $blocco);
        }

        return $this->tornaAlleQuote($quota)->with('success', 'Quota eliminata con successo.');
    }

    /**
     * Autocomplete soci per il form quota (JSON, scoped sul tenant dal global scope).
     */
    public function sociSearch(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Quota::class);

        $q = trim((string) $request->query('q', ''));

        if ($q === '') {
            return response()->json([]);
        }

        $soci = Socio::query()
            ->ammessi()
            ->where(function ($query) use ($q) {
                $query->where('nome', 'like', "%{$q}%")
                    ->orWhere('cognome', 'like', "%{$q}%");
            })
            ->orderBy('cognome')
            ->orderBy('nome')
            ->limit(20)
            ->get(['id', 'nome', 'cognome'])
            ->map(fn (Socio $socio) => [
                'id' => $socio->id,
                'nome_completo' => trim($socio->cognome.' '.$socio->nome),
            ])
            ->values();

        return response()->json($soci);
    }
}

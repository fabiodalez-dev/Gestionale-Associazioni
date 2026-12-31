<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ElencoApi;
use App\Http\Controllers\Controller;
use App\Models\Prenotazione;
use App\Models\PrenotazionePartecipante;
use App\Models\PrenotazioneRiga;
use App\Models\Utente;
use App\Support\OraItaliana;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** REST API v1 — prenotazioni agli eventi, in sola lettura (permesso prenotazioni:read, #325). */
class PrenotazioneApiController extends Controller
{
    use ElencoApi;

    /**
     * GET /api/v1/prenotazioni — lista paginata; filtri evento_id e stato.
     *
     * @response array{success: bool, total: int, page: int, limit: int, prenotazioni: list<array{id: string, associazione_id: string, codice: string, stato: string, evento_id: string, evento: string|null, data_evento: string|null, nome: string|null, cognome: string|null, email: string|null, socio_id: string|null, posti: int, posti_entrati: int, importo_totale: string|null, gateway: string|null, pagata_at: string|null, annullata_at: string|null, checkin_at: string|null, created_at: string|null}>}
     */
    #[QueryParameter('stato', 'in_attesa_pagamento, in_approvazione, acconto_pagato, confermata, lista_attesa, annullata o scaduta', type: 'string')]
    #[QueryParameter('evento_id', 'Solo le prenotazioni di questo evento', type: 'string')]
    #[QueryParameter('associazione_id', 'Con una credenziale globale: solo questa associazione', type: 'string')]
    #[QueryParameter('page', 'Pagina, da 1', type: 'int')]
    #[QueryParameter('limit', 'Voci per pagina, da 1 a 100', type: 'int')]
    public function index(Request $request): JsonResponse
    {
        $stato = $this->stato($request, Prenotazione::STATI);
        if ($stato instanceof JsonResponse) {
            return $stato;
        }
        $eventoId = $request->query('evento_id');
        if ($eventoId !== null && (! is_string($eventoId) || ! $this->isUuid($eventoId))) {
            return $this->apiError(400, 'invalid_id', 'evento_id non valido.');
        }

        return $this->elenco($request, 'prenotazioni', $this->query()
            ->when($stato, fn (Builder $q) => $q->where('stato', $stato))
            ->when($eventoId, fn (Builder $q) => $q->where('evento_id', $eventoId)), $this->riga(...));
    }

    /**
     * GET /api/v1/prenotazioni/{id} — dettaglio con tariffe e partecipanti.
     *
     * @response array{success: bool, prenotazione: array{id: string, associazione_id: string, codice: string, stato: string, evento_id: string, evento: string|null, data_evento: string|null, nome: string|null, cognome: string|null, email: string|null, socio_id: string|null, posti: int, posti_entrati: int, importo_totale: string|null, gateway: string|null, pagata_at: string|null, annullata_at: string|null, checkin_at: string|null, created_at: string|null, note: string|null, motivo_annullamento: string|null, righe: list<array{nome: string, prezzo: string, quantita: int, extra: bool}>, partecipanti: list<array{posto: int, nome: string|null, cognome: string|null, codice_fiscale: string|null, data_nascita: string|null, tariffa: string|null}>|null}}
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $prenotazione = $this->visibili($this->query(), $this->apiClient($request))->whereKey($id)->first();
        if ($prenotazione === null) {
            return $this->apiError(404, 'not_found', 'Prenotazione non trovata.');
        }

        return response()->json(['success' => true, 'prenotazione' => $this->riga($prenotazione) + [
            'note' => $prenotazione->note,
            'motivo_annullamento' => $prenotazione->motivo_annullamento,
            'righe' => $prenotazione->righe()->withoutGlobalScope('associazione')->get()->map(fn (PrenotazioneRiga $r): array => [
                'nome' => $r->nome, 'prezzo' => $r->prezzo, 'quantita' => $r->quantita, 'extra' => (bool) $r->extra,
            ]),
            'partecipanti' => ! $this->vedePartecipanti($request, $prenotazione) ? null : $prenotazione->partecipanti()->withoutGlobalScope('associazione')->get()->map(fn (PrenotazionePartecipante $p): array => [
                'posto' => $p->posto, 'nome' => $p->nome, 'cognome' => $p->cognome, 'codice_fiscale' => $p->codice_fiscale, 'data_nascita' => $p->data_nascita?->toDateString(), 'tariffa' => $p->tariffa,
            ]),
        ]]);
    }

    /** Codici fiscali e date di nascita anche di chi non è socio: con un token, solo a chi può modificare l'evento, come nella sua pagina. */
    private function vedePartecipanti(Request $request, Prenotazione $prenotazione): bool
    {
        $utente = $request->attributes->get('api_utente');

        return ! $utente instanceof Utente || ($prenotazione->evento !== null && Gate::forUser($utente)->allows('update', $prenotazione->evento));
    }

    /** @return Builder<Prenotazione> */
    private function query(): Builder
    {
        return Prenotazione::allTenants()->with([
            'evento' => fn ($q) => $q->withoutGlobalScope('associazione')->withTrashed(),
            'account' => fn ($q) => $q->withoutGlobalScope('associazione')->withTrashed(),
        ]);
    }

    /** @return array<string, mixed> */
    private function riga(Prenotazione $prenotazione): array
    {
        $evento = $prenotazione->evento;

        return [
            'id' => $prenotazione->id,
            'associazione_id' => $prenotazione->associazione_id,
            'codice' => $prenotazione->codice,
            'stato' => $prenotazione->stato,
            'evento_id' => $prenotazione->evento_id,
            'evento' => $evento?->titolo,
            'data_evento' => $evento?->data_evento === null ? null : OraItaliana::istante($evento->data_evento)->format('c'),
            'nome' => $prenotazione->titolare()?->nome,
            'cognome' => $prenotazione->titolare()?->cognome,
            'email' => $prenotazione->account?->email,
            // Se ha prenotato un tutore, il socio è chi partecipa
            'socio_id' => $prenotazione->socio_tutelato_id ?? $prenotazione->account?->socio_id,
            'posti' => $prenotazione->posti,
            'posti_entrati' => $prenotazione->posti_entrati,
            'importo_totale' => $prenotazione->importo_totale,
            'gateway' => $prenotazione->gateway,
            'pagata_at' => $prenotazione->pagata_at?->toIso8601String(),
            'annullata_at' => $prenotazione->annullata_at?->toIso8601String(),
            'checkin_at' => $prenotazione->checkin_at?->toIso8601String(),
            'created_at' => $prenotazione->created_at?->toIso8601String(),
        ];
    }
}

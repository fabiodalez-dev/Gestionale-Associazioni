<?php

namespace App\Http\Controllers\Eventi;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Evento;
use App\Models\PagamentoDaVerificare;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\TariffaEvento;
use App\Models\Utente;
use App\Notifications\Prenotazioni\BigliettoPrenotazioneNotification;
use App\Policies\PrenotazionePolicy;
use App\Services\Prenotazioni\DestinatarioPrenotazione;
use App\Services\Prenotazioni\PrenotazioneException;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Services\RegistroAttivita\Annota;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Tab "Prenotazioni" di un evento (admin, docs/PIANO-PRENOTAZIONI.md
 * sezione Admin): lista con account/posti/stato/pagamento/check-in,
 * conferma manuale dei pagamenti offline, annullo (con promozione
 * automatica della lista d'attesa), promozione manuale FIFO, reinvio
 * del biglietto (best-effort) ed export CSV.
 *
 * Tutte le transizioni di stato passano dal PrenotazioneService
 * (mutex per-evento): qui non si toccano mai i posti direttamente.
 * Un evento di un altro tenant produce 404 (binding scoped).
 */
class PrenotazioneEventoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly PrenotazioneService $prenotazioni) {}

    /**
     * Lista prenotazioni dell'evento con filtro stato e conteggi in testa
     * (posti confermati / riservati / in coda rispetto alla capienza).
     */
    public function index(Request $request, Evento $evento): View
    {
        $this->authorize('view', $evento);

        $stato = (string) $request->query('stato', 'all');
        if (! in_array($stato, Prenotazione::STATI, true)) {
            $stato = 'all';
        }

        $prenotazioni = $evento->prenotazioni()
            ->with([
                'account' => fn ($q) => $q->withTrashed(),
                'checkinUtente',
                'righe',
                'pagamenti',
                'rimborsi',
                'socioTutelato',
            ])
            ->when($stato !== 'all', fn ($q) => $q->where('stato', $stato))
            ->orderByDesc('created_at')
            ->paginate(50)
            ->withQueryString();

        return view('eventi.prenotazioni', [
            'evento' => $evento,
            'prenotazioni' => $prenotazioni,
            'inRitardo' => PagamentoDaVerificare::inRitardoPer($prenotazioni->getCollection()->toBase()),
            'conteggi' => $this->conteggi($evento),
            'stato' => $stato,
            'stati' => Prenotazione::STATI,
        ]);
    }

    /** Il modulo con cui la segreteria prenota per un socio, anche senza account. */
    public function create(Evento $evento): View|RedirectResponse
    {
        $this->authorize('update', $evento);
        $this->authorize('viewAny', Socio::class);
        if (! $evento->accettaDallaSegreteria()) {
            return redirect()->route('eventi.prenotazioni.index', $evento)->with('error', 'Si può prenotare solo per un evento pubblicato, non annullato e non ancora iniziato.');
        }
        $tariffe = $evento->tariffe()->attive()->orderByDesc('prezzo')->get();

        return view('eventi.prenotazione-nuova', [
            'evento' => $evento,
            'tariffe' => $tariffe,
            'aPagamento' => (float) $evento->prezzo > 0 || $tariffe->contains(fn (TariffaEvento $t) => (float) $t->prezzo > 0),
            'liberi' => $evento->capienza === null ? null : max(0, $evento->capienza - Prenotazione::postiOccupati($evento->id)),
            'soci' => Socio::query()->whereNotIn('stato', Socio::STATI_FUORI)->orderBy('cognome')->orderBy('nome')->get(['id', 'nome', 'cognome', 'numero_socio']),
            'termine' => $this->termineProposto($evento),
            'ultimo' => $this->ultimoGiorno($evento),
        ]);
    }

    public function store(Request $request, Evento $evento): RedirectResponse
    {
        $this->authorize('update', $evento);
        $this->authorize('viewAny', Socio::class);
        $dati = $request->validate([
            'socio_id' => ['required', 'uuid'],
            'posti' => ['nullable', 'integer', 'min:1', 'max:'.PrenotazioneService::POSTI_SEGRETERIA],
            'tariffe' => ['nullable', 'array'],
            'tariffe.*' => ['integer', 'min:0', 'max:'.PrenotazioneService::POSTI_SEGRETERIA],
            'entro' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.OraItaliana::adesso()->toDateString(), 'before_or_equal:'.$this->ultimoGiorno($evento)->toDateString()],
        ], [
            'entro.before_or_equal' => 'Il pagamento va chiesto entro il '.$this->ultimoGiorno($evento)->format('d/m/Y').'.',
        ], ['socio_id' => 'socio', 'entro' => 'termine per pagare']);

        // Solo fra quelli che chi è collegato può vedere
        $socio = Socio::query()->whereNotIn('stato', Socio::STATI_FUORI)->find($dati['socio_id']);
        if ($socio === null) {
            throw ValidationException::withMessages(['socio_id' => 'Scegli un socio dall\'elenco.']);
        }
        /** @var Utente $utente */
        $utente = $request->user();
        $entro = isset($dati['entro']) ? Carbon::parse($dati['entro']) : $this->termineProposto($evento);

        try {
            $prenotazione = $this->prenotazioni->creaPerSocio($evento, $socio, $utente, (int) ($dati['posti'] ?? 1), array_map(intval(...), $dati['tariffe'] ?? []), OraItaliana::istante($entro->endOfDay())->utc());
        } catch (PrenotazioneException $e) {
            return redirect()->route('eventi.prenotazioni.create', $evento)->withInput()->with('error', $e->getMessage());
        }

        $messaggio = "Prenotazione {$prenotazione->codice} per {$socio->nome_completo}: ".match ($prenotazione->stato) {
            Prenotazione::STATO_CONFERMATA => 'confermata.',
            Prenotazione::STATO_LISTA_ATTESA => 'in lista d\'attesa, i posti sono esauriti.',
            default => 'da pagare € '.number_format($prenotazione->importoDovuto(), 2, ',', '.').' entro il '.$prenotazione->pagareEntro()?->format('d/m/Y').', poi i posti si liberano.',
        };
        if (DestinatarioPrenotazione::di($prenotazione) === null) {
            $messaggio .= ' Non ha un indirizzo email che funziona: avvisalo tu.';
        }
        if ($evento->chiedeDati()) {
            $messaggio .= ' Controlla in «Dati dei partecipanti» se manca qualcosa: la presa visione, per esempio, va chiesta alla persona.';
        }

        return redirect()->route('eventi.prenotazioni.index', $evento)->with('success', $messaggio);
    }

    /** Il giorno del saldo se si paga in due volte, altrimenti quello dell'evento. */
    private function ultimoGiorno(Evento $evento): CarbonInterface
    {
        return $evento->saldoEntro() ?? $evento->data_evento->copy()->startOfDay();
    }

    private function termineProposto(Evento $evento): CarbonInterface
    {
        return OraItaliana::adesso()->startOfDay()->addDays(7)->min($this->ultimoGiorno($evento));
    }

    /**
     * Conferma manuale di un pagamento ricevuto offline (contanti,
     * bonifico, ...): delega a onPagamentoCompletato, che è idempotente
     * e riconferma una prenotazione scaduta solo se i posti ci sono
     * ancora: altrimenti lo dice, e decide chi registra.
     */
    public function confermaPagamento(Request $request, Evento $evento, string $prenotazione): RedirectResponse
    {
        $this->authorize('update', $evento);

        /** @var Prenotazione $record */
        $record = $evento->prenotazioni()->findOrFail($prenotazione);

        if (! in_array($record->stato, [Prenotazione::STATO_IN_ATTESA_PAGAMENTO, Prenotazione::STATO_ACCONTO_PAGATO, Prenotazione::STATO_SCADUTA], true)
            || $record->pagata_at !== null) {
            return redirect()
                ->route('eventi.prenotazioni.index', $evento)
                ->with('error', 'La prenotazione non è in attesa di pagamento.');
        }

        /** @var Utente $utente */
        $utente = $request->user();

        $transazione = 'manuale-'.$utente->id.'-'.now()->format('YmdHis');
        $parziale = $record->pagamentoDovuto();
        if ($parziale !== null) {
            // La pagina può essere vecchia: si registra solo la parte che mostrava
            if ($request->filled('pagamento') && $request->input('pagamento') !== $parziale->id) {
                return redirect()->route('eventi.prenotazioni.index', $evento)->with('error', 'Questo pagamento risulta già registrato: controlla la prenotazione.');
            }
            try {
                $this->prenotazioni->onPagamentoParzialeCompletato($parziale->id, $evento->associazione_id, 'offline', $transazione);
            } catch (PrenotazioneException $e) {
                return redirect()->route('eventi.prenotazioni.index', $evento)->with('error', $e->getMessage());
            }

            return redirect()->route('eventi.prenotazioni.index', $evento)
                ->with('success', ucfirst($parziale->tipo)." registrato per la prenotazione {$record->codice}.");
        }

        try {
            $this->prenotazioni->onPagamentoCompletato($record->id, $evento->associazione_id, 'offline', $transazione);
        } catch (PrenotazioneException $e) {
            return redirect()->route('eventi.prenotazioni.index', $evento)->with('error', $e->getMessage());
        }

        return redirect()
            ->route('eventi.prenotazioni.index', $evento)
            ->with('success', "Pagamento registrato: prenotazione {$record->codice} confermata.");
    }

    /**
     * Annullo da admin (sempre consentito dalla macchina a stati):
     * il rilascio dei posti innesca la promozione FIFO della lista
     * d'attesa nella stessa transazione.
     */
    public function annulla(Request $request, Evento $evento, string $prenotazione): RedirectResponse
    {
        $this->authorize('update', $evento);

        $validated = $request->validate([
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var Prenotazione $record */
        $record = $evento->prenotazioni()->findOrFail($prenotazione);

        /** @var Utente $utente */
        $utente = $request->user();

        try {
            $this->prenotazioni->annulla($record, $utente, $validated['motivo'] ?? null);
        } catch (PrenotazioneException $e) {
            return redirect()
                ->route('eventi.prenotazioni.index', $evento)
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('eventi.prenotazioni.index', $evento)
            ->with('success', "Prenotazione {$record->codice} annullata.");
    }

    /**
     * Approvazione di una prenotazione 'in_approvazione' (eventi con
     * richiede_approvazione): gratuito → confermata, a pagamento →
     * in_attesa_pagamento con la finestra dei 30 minuti. Tutto nel
     * mutex per-evento del service.
     */
    public function approvaPrenotazione(Request $request, Evento $evento, string $prenotazione): RedirectResponse
    {
        $this->authorize('update', $evento);

        /** @var Prenotazione $record */
        $record = $evento->prenotazioni()->findOrFail($prenotazione);

        /** @var Utente $utente */
        $utente = $request->user();

        try {
            $record = $this->prenotazioni->approva($record, $utente);
        } catch (PrenotazioneException $e) {
            return redirect()
                ->route('eventi.prenotazioni.index', $evento)
                ->with('error', $e->getMessage());
        }

        $messaggio = $record->stato === Prenotazione::STATO_CONFERMATA
            ? "Prenotazione {$record->codice} approvata e confermata."
            : "Prenotazione {$record->codice} approvata: l'utente ha 30 minuti per completare il pagamento.";

        return redirect()
            ->route('eventi.prenotazioni.index', $evento)
            ->with('success', $messaggio);
    }

    /**
     * Rifiuto di una prenotazione 'in_approvazione' con motivo obbligatorio
     * (comunicato all'account): la prenotazione viene annullata e i posti
     * rilasciati promuovono la lista d'attesa.
     */
    public function rifiutaPrenotazione(Request $request, Evento $evento, string $prenotazione): RedirectResponse
    {
        $this->authorize('update', $evento);

        $validated = $request->validate([
            'motivo' => ['required', 'string', 'max:500'],
        ], [
            'motivo.required' => 'Il motivo del rifiuto è obbligatorio: viene comunicato al richiedente.',
        ]);

        /** @var Prenotazione $record */
        $record = $evento->prenotazioni()->findOrFail($prenotazione);

        /** @var Utente $utente */
        $utente = $request->user();

        try {
            $this->prenotazioni->rifiuta($record, $utente, $validated['motivo']);
        } catch (PrenotazioneException $e) {
            return redirect()
                ->route('eventi.prenotazioni.index', $evento)
                ->with('error', $e->getMessage());
        }

        return redirect()
            ->route('eventi.prenotazioni.index', $evento)
            ->with('success', "Prenotazione {$record->codice} rifiutata: i posti liberati promuovono la lista d'attesa.");
    }

    /**
     * Promozione manuale della lista d'attesa (FIFO stretto, stesso
     * algoritmo dello scheduler): utile dopo un aumento di capienza.
     */
    public function promuovi(Request $request, Evento $evento): RedirectResponse
    {
        $this->authorize('update', $evento);

        $promosse = $this->prenotazioni->promuoviListaAttesa($evento->id);

        $messaggio = count($promosse) === 0
            ? 'Nessuna prenotazione promuovibile: lista d\'attesa vuota o posti insufficienti per la prima in coda.'
            : (count($promosse) === 1
                ? '1 prenotazione promossa dalla lista d\'attesa.'
                : count($promosse).' prenotazioni promosse dalla lista d\'attesa.');

        return redirect()
            ->route('eventi.prenotazioni.index', $evento)
            ->with(count($promosse) > 0 ? 'success' : 'warning', $messaggio);
    }

    /**
     * Reinvio del biglietto via email (best-effort: un errore SMTP non
     * blocca l'admin, viene segnalato senza interrompere il flusso).
     */
    public function reinviaBiglietto(Request $request, Evento $evento, string $prenotazione): RedirectResponse
    {
        $this->authorize('update', $evento);

        /** @var Prenotazione $record */
        $record = $evento->prenotazioni()->findOrFail($prenotazione);

        if ($record->stato !== Prenotazione::STATO_CONFERMATA) {
            return redirect()
                ->route('eventi.prenotazioni.index', $evento)
                ->with('error', 'Il biglietto si può reinviare solo per le prenotazioni confermate.');
        }

        $account = DestinatarioPrenotazione::di($record);

        if ($account === null || blank(DestinatarioPrenotazione::email($account))
            || ($account instanceof Account && $record->socio_tutelato_id !== null
                && (! $account->hasVerifiedEmail() || ! app(PrenotazionePolicy::class)->view($account, $record)))) {
            return redirect()
                ->route('eventi.prenotazioni.index', $evento)
                ->with('error', 'Chi ha prenotato non è raggiungibile via email.');
        }

        try {
            $account->notify(new BigliettoPrenotazioneNotification($record));
        } catch (\Throwable $e) {
            Log::warning('Reinvio biglietto fallito', [
                'prenotazione_id' => $record->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()
                ->route('eventi.prenotazioni.index', $evento)
                ->with('error', 'Invio email non riuscito: riprova più tardi o verifica le impostazioni SMTP.');
        }

        return redirect()
            ->route('eventi.prenotazioni.index', $evento)
            ->with('success', "Biglietto {$record->codice} reinviato a ".DestinatarioPrenotazione::email($account).'.');
    }

    /**
     * Export CSV delle prenotazioni (rispetta il filtro stato corrente).
     * Separatore ';' e BOM UTF-8 per Excel italiano (pattern partecipanti).
     */
    public function export(Request $request, Evento $evento): StreamedResponse
    {
        $this->authorize('view', $evento);

        $stato = (string) $request->query('stato', 'all');
        if (! in_array($stato, Prenotazione::STATI, true)) {
            $stato = 'all';
        }

        $prenotazioni = $evento->prenotazioni()
            ->with([
                'account' => fn ($q) => $q->withTrashed(),
                'checkinUtente',
                'righe',
                'pagamenti',
                'socioTutelato',
            ])
            ->when($stato !== 'all', fn ($q) => $q->where('stato', $stato))
            ->orderByDesc('created_at')
            ->get();

        $filename = 'prenotazioni-'.Str::slug($evento->titolo ?: 'evento').'.csv';

        Annota::esportazione($evento, 'Elenco delle prenotazioni', $prenotazioni->count(), ['stato' => $stato !== 'all']);

        $vedeSoci = Gate::allows('viewAny', Socio::class);

        return response()->streamDownload(function () use ($prenotazioni, $vedeSoci) {
            $out = fopen('php://output', 'w');
            // BOM UTF-8 per Excel
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga([
                'Codice', 'Cognome', 'Nome', 'Email', 'Posti', 'Stato',
                'Importo', 'Gateway', 'Pagata il', 'Posti entrati', 'Check-in', 'Operatore check-in', 'Creata il', 'Tariffe', 'Versato', 'Saldo entro',
            ]), ';');

            foreach ($prenotazioni as $p) {
                fputcsv($out, CellaSicura::riga([
                    $p->codice,
                    $p->titolare()?->cognome,
                    $p->titolare()?->nome,
                    // L'email di una scheda la vede chi vede i soci
                    $p->account_id !== null || $vedeSoci ? $p->titolare()?->email : null,
                    $p->posti,
                    $p->stato,
                    number_format((float) $p->importo_totale, 2, ',', ''),
                    $p->gateway,
                    OraItaliana::di($p->pagata_at)?->format('d/m/Y H:i'),
                    // Ingressi registrati (issue #19): con più posti
                    // l'entrata può essere parziale
                    (int) $p->posti_entrati,
                    OraItaliana::di($p->checkin_at)?->format('d/m/Y H:i'),
                    $p->checkinUtente?->nome_completo,
                    OraItaliana::di($p->created_at)?->format('d/m/Y H:i'),
                    $p->righe->map(fn ($r) => $r->quantita.' × '.$r->nome)->implode(', '),
                    number_format($p->versato(), 2, ',', ''),
                    $p->pagamentoDovuto()?->entro?->format('d/m/Y'),
                ]), ';');
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Conteggi di testa: posti confermati / riservati / in coda + numero
     * prenotazioni per stato (sola lettura, fuori dal mutex).
     *
     * @return array<string, int|null>
     */
    private function conteggi(Evento $evento): array
    {
        $posti = $evento->prenotazioni()
            ->selectRaw('stato, SUM(posti) as posti, COUNT(*) as numero')
            ->groupBy('stato')
            ->get()
            ->keyBy('stato');

        return [
            'posti_confermati' => (int) ($posti[Prenotazione::STATO_CONFERMATA]->posti ?? 0),
            // Riservati = in attesa di pagamento + acconto pagato + in approvazione (entrambi consumano posti)
            'posti_riservati' => (int) ($posti[Prenotazione::STATO_IN_ATTESA_PAGAMENTO]->posti ?? 0)
                + (int) ($posti[Prenotazione::STATO_ACCONTO_PAGATO]->posti ?? 0)
                + (int) ($posti[Prenotazione::STATO_IN_APPROVAZIONE]->posti ?? 0),
            'posti_in_coda' => (int) ($posti[Prenotazione::STATO_LISTA_ATTESA]->posti ?? 0),
            'numero_confermate' => (int) ($posti[Prenotazione::STATO_CONFERMATA]->numero ?? 0),
            'numero_riservate' => (int) ($posti[Prenotazione::STATO_IN_ATTESA_PAGAMENTO]->numero ?? 0)
                + (int) ($posti[Prenotazione::STATO_ACCONTO_PAGATO]->numero ?? 0)
                + (int) ($posti[Prenotazione::STATO_IN_APPROVAZIONE]->numero ?? 0),
            'numero_in_coda' => (int) ($posti[Prenotazione::STATO_LISTA_ATTESA]->numero ?? 0),
            'numero_da_approvare' => (int) ($posti[Prenotazione::STATO_IN_APPROVAZIONE]->numero ?? 0),
            'capienza' => $evento->capienza,
        ];
    }
}

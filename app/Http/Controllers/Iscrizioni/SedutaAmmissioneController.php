<?php

namespace App\Http\Controllers\Iscrizioni;

use App\Http\Controllers\Concerns\AvvisaGiornoChiuso;
use App\Http\Controllers\Controller;
use App\Http\Requests\Iscrizioni\RegistraAmmissioniRequest;
use App\Models\Associazione;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\SedutaAmmissione;
use App\Models\Utente;
use App\Services\Iscrizioni\AllegatoAmmissioni;
use App\Services\Iscrizioni\SedutaAmmissioni;
use App\Services\RegistroAttivita\Annota;
use App\Support\PerimetroSedi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Ammissione dei soci in una riunione del direttivo: candidati, voti,
 * delibera e PDF da allegare al verbale. Servono insieme i permessi sulle
 * riunioni e sulle richieste di iscrizione.
 */
class SedutaAmmissioneController extends Controller
{
    use AvvisaGiornoChiuso;

    public function __construct(private readonly SedutaAmmissioni $sedute, private readonly AllegatoAmmissioni $allegato) {}

    public function show(Riunione $riunione): View|RedirectResponse
    {
        $this->consenti('view', $riunione);
        if ($riunione->isAssemblea()) {
            return redirect()->route('riunioni.show', $riunione);
        }
        $seduta = $riunione->sedutaAmmissione;
        $candidati = $seduta === null ? collect() : $this->sedute->candidati($seduta);

        return view('iscrizioni.seduta', [
            'riunione' => $riunione->load('verbale'),
            'seduta' => $seduta,
            'candidati' => $candidati,
            'altre' => $seduta?->registrata() || $riunione->stato === Riunione::STATO_ANNULLATA ? collect() : RichiestaIscrizione::query()->inAttesa()
                ->whereNotIn('id', $candidati->pluck('richiesta_id'))
                ->whereDoesntHave('sedute', fn ($q) => $q->whereNotNull('esito')->whereNull('conclusa_at'))
                ->with(['socio' => fn ($q) => $q->withoutGlobalScopes(), 'socio.tipoSocio', 'account'])->perDataDomanda()->get(),
            'votanti' => $this->sedute->votanti($riunione, $seduta?->punto_indice),
            'giorni' => Associazione::query()->findOrFail($riunione->associazione_id)->iscrizioni()->giorni_decisione,
            'gestisce' => Gate::allows('update', $riunione) && Gate::allows('gestisci', new RichiestaIscrizione),
            'completa' => $seduta?->completa() ?? false,
        ]);
    }

    public function porta(Request $request): RedirectResponse
    {
        Gate::authorize('gestisci', new RichiestaIscrizione);
        $dati = $request->validate([
            'riunione_id' => ['required', 'uuid'],
            'richieste' => ['required', 'array', 'max:500'],
            'richieste.*' => ['uuid', 'distinct'],
        ], ['riunione_id.required' => 'Scegli la riunione.', 'richieste.required' => 'Scegli almeno una domanda.']);
        $riunione = Riunione::query()->findOrFail($dati['riunione_id']);
        $this->consenti('update', $riunione);
        $numero = $this->sedute->porta($riunione, array_values($dati['richieste']));

        return $this->allaSeduta($riunione)->with('success', $numero === 1 ? 'Domanda portata in seduta.' : "{$numero} domande portate in seduta.");
    }

    public function togli(Riunione $riunione, string $candidato): RedirectResponse
    {
        $this->consenti('update', $riunione);
        $this->sedute->togli($this->seduta($riunione), $candidato);

        return $this->allaSeduta($riunione)->with('success', 'Domanda tolta dalla seduta: resta in attesa fra le richieste.');
    }

    public function delibera(RegistraAmmissioniRequest $request, Riunione $riunione): RedirectResponse
    {
        $this->consenti('update', $riunione);
        $this->seduta($riunione);
        $fuori = $this->sedute->registra($riunione, ['anno_tesseramento' => $request->annoTesseramento()] + $request->validated(), $this->utente($request));
        $risposta = $this->applica($request, $riunione, false);

        $scadenza = $request->validated('quota_scadenza');
        $this->avvisaSeGiornoChiuso($risposta, $scadenza === null ? null : Carbon::parse($scadenza), null, $riunione->associazione_id);

        return $fuori === null || $fuori === [] ? $risposta : $this->aggiungiAvviso($risposta, 'Già decise da altri e tolte da questa delibera: '.implode(', ', $fuori).'.');
    }

    /** Riprende gli esiti non ancora applicati; con «riprova» anche quelli andati in errore. */
    public function prosegui(Request $request, Riunione $riunione): RedirectResponse
    {
        $this->consenti('update', $riunione);

        return $this->applica($request, $riunione, $request->boolean('riprova'));
    }

    public function pdf(Riunione $riunione): Response
    {
        $this->consenti('view', $riunione);
        $seduta = $this->seduta($riunione);
        abort_unless($seduta->candidati()->exists(), 404);

        Annota::esportazione($seduta, 'Elenco delle domande della seduta', $seduta->candidati()->count());

        return response($this->allegato->pdf($seduta), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->allegato->nomeFile($seduta).'"',
        ]);
    }

    public function allega(Request $request, Riunione $riunione): RedirectResponse
    {
        $this->consenti('update', $riunione);
        $seduta = $this->seduta($riunione);
        abort_if($riunione->verbale === null || ! $seduta->completa(), 404);
        Gate::authorize('update', $riunione->verbale);
        if ($this->allegato->perderebbeDati($seduta, $riunione->verbale)) {
            return $this->allaSeduta($riunione)->with('warning', 'L\'allegato nel verbale non è stato sostituito: contiene dati di domande respinte che sono già stati cancellati, e andrebbero persi.');
        }
        $this->allegato->allega($seduta, $riunione->verbale, $this->utente($request)->id);

        return $this->allaSeduta($riunione)->with('success', 'Allegato aggiunto al verbale.');
    }

    private function applica(Request $request, Riunione $riunione, bool $riprova): RedirectResponse
    {
        $seduta = $this->seduta($riunione);
        abort_unless($seduta->registrata(), 404);
        if (! $this->sedute->prosegui($seduta, $this->utente($request), $riprova)) {
            return $this->allaSeduta($riunione)->with('message', 'La delibera è già in corso di registrazione: aggiorna la pagina tra qualche secondo.');
        }
        if (! $seduta->completa()) {
            return $this->allaSeduta($riunione);
        }
        $verbale = $riunione->verbale()->first();
        if ($verbale?->firmato()) {
            return $this->allaSeduta($riunione)->with('warning', 'Delibera registrata. Il verbale è già firmato, quindi l\'allegato non è stato aggiunto: riapri il verbale per metterlo.');
        }
        if ($verbale !== null && Gate::allows('update', $verbale)) {
            try {
                $this->allegato->allega($seduta, $verbale, $this->utente($request)->id);
            } catch (Throwable $e) {
                // Le ammissioni sono fatte: l'allegato si può aggiungere dopo dal suo pulsante
                report($e);
            }
        }

        return $this->allaSeduta($riunione)->with('success', 'Delibera registrata.');
    }

    private function allaSeduta(Riunione $riunione): RedirectResponse
    {
        return redirect()->route('riunioni.ammissioni', $riunione);
    }

    private function seduta(Riunione $riunione): SedutaAmmissione
    {
        return SedutaAmmissione::query()->where('riunione_id', $riunione->id)->firstOrFail();
    }

    private function consenti(string $azione, Riunione $riunione): void
    {
        Gate::authorize($azione, $riunione);
        $azione === 'view' ? Gate::authorize('viewAny', RichiestaIscrizione::class) : Gate::authorize('gestisci', new RichiestaIscrizione);
        // La seduta riguarda tutta l'associazione: chi vede una sola sede avrebbe un elenco incompleto
        abort_if(PerimetroSedi::limitato(), 403);
    }

    private function utente(Request $request): Utente
    {
        /** @var Utente $utente */
        $utente = $request->user();

        return $utente;
    }
}

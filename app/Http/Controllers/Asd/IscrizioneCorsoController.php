<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\IscrizioneCorsoRequest;
use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\PeriodoCorso;
use App\Models\PianoAbbonamento;
use App\Models\ServizioCorso;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CertificatiMedici;
use App\Services\Asd\CorsiService;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Iscrizioni ai corsi (modalità ASD/SSD, issue #83): dalla scheda del
 * socio (tab Sport), cambio di stato e rimozione dalla scheda del corso.
 */
class IscrizioneCorsoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly CorsiService $corsi) {}

    public function store(IscrizioneCorsoRequest $request, Socio $socio): RedirectResponse
    {
        $this->authorize('view', $socio);
        $this->authorize('create', IscrizioneCorso::class);

        /** @var Corso $corso */
        $corso = Corso::query()->findOrFail($request->validated('corso_id'));
        $piano = filled($request->validated('piano_id'))
            ? PianoAbbonamento::query()->findOrFail($request->validated('piano_id'))
            : null;
        /** @var Utente $operatore */
        $operatore = $request->user();

        $iscrizione = $this->corsi->iscrivi(
            $corso,
            $socio,
            $piano,
            filled($request->validated('data_inizio')) ? Carbon::parse((string) $request->validated('data_inizio')) : null,
            (int) ($request->validated('periodi') ?? 1),
            $request->boolean('genera_quota', true),
            $request->validated('note'),
            $operatore,
            // Valgono solo i servizi del corso scelto: quelli spuntati per un
            // altro corso nello stesso form si ignorano
            ServizioCorso::query()->where('corso_id', $corso->id)
                ->whereIn('id', (array) ($request->validated('servizi') ?? []))
                ->pluck('id')
                ->all(),
            PeriodoCorso::query()->where('corso_id', $corso->id)
                ->whereIn('id', (array) ($request->validated('periodi_scelti') ?? []))
                ->pluck('id')
                ->all(),
        );

        $messaggio = $iscrizione->stato === IscrizioneCorso::STATO_LISTA_ATTESA
            ? "Il corso «{$corso->nome}» è al completo: {$socio->nome_completo} è in lista d'attesa."
            : "{$socio->nome_completo} iscritto al corso «{$corso->nome}».";

        $redirect = redirect()->route('soci.show', ['socio' => $socio, 'tab' => 'sport'])->with('success', $messaggio);

        $avviso = $this->avvisoCertificato($corso, $socio, $operatore);

        return $avviso !== null ? $redirect->with('warning', $avviso) : $redirect;
    }

    public function update(Request $request, Corso $corso, IscrizioneCorso $iscrizione): RedirectResponse
    {
        abort_unless($iscrizione->corso_id === $corso->id, 404);
        $this->authorize('update', $iscrizione);

        $dati = $request->validate(IscrizioneCorsoRequest::regoleStato(), [], ['stato' => 'stato']);
        /** @var Utente $operatore */
        $operatore = $request->user();

        $promossa = $this->corsi->cambiaStato($iscrizione, (string) $dati['stato'], $operatore);

        $tolte = $this->corsi->quoteTolteAlRitiro();
        $ritiro = $tolte > 0
            ? ' '.($tolte === 1 ? 'Eliminata 1 quota non pagata' : "Eliminate {$tolte} quote non pagate").' di periodi non ancora cominciati; restano quelle pagate, quelle scadute, quelle di periodi già cominciati e quelle con un pagamento online in corso.'
            : '';

        return redirect()->route('corsi.show', $corso)->with('success', 'Iscrizione aggiornata.'.$ritiro.$this->messaggioPromozione($promossa));
    }

    /**
     * Cambio dei periodi di un'iscrizione a un centro estivo, dalla scheda
     * del corso. Un rifiuto (periodo al completo, quota pagata con un totale
     * diverso) torna come messaggio d'errore.
     */
    public function periodi(Request $request, Corso $corso, IscrizioneCorso $iscrizione): RedirectResponse
    {
        abort_unless($iscrizione->corso_id === $corso->id, 404);
        $this->authorize('update', $iscrizione);

        $dati = $request->validate(IscrizioneCorsoRequest::regolePeriodi(), [], ['periodi_scelti' => 'periodi']);
        /** @var Utente $operatore */
        $operatore = $request->user();

        try {
            $promossa = $this->corsi->modificaPeriodi($iscrizione, (array) $dati['periodi_scelti'], $operatore);
        } catch (ValidationException $e) {
            return redirect()->route('corsi.show', $corso)->with('error', collect($e->errors())->flatten()->implode(' '));
        }

        return redirect()->route('corsi.show', $corso)->with('success', 'Periodi aggiornati.'.$this->messaggioPromozione($promossa));
    }

    /**
     * Rimozione di un'iscrizione inserita per errore, senza quota (con una
     * quota si segna come ritirata). Il posto liberato va al primo in lista
     * d'attesa.
     */
    public function destroy(Request $request, Corso $corso, IscrizioneCorso $iscrizione): RedirectResponse
    {
        abort_unless($iscrizione->corso_id === $corso->id, 404);
        $this->authorize('delete', $iscrizione);

        /** @var Utente $operatore */
        $operatore = $request->user();
        $promossa = $this->corsi->elimina($iscrizione, $operatore);

        return redirect()->route('corsi.show', $corso)->with('success', 'Iscrizione eliminata.'.$this->messaggioPromozione($promossa));
    }

    private function messaggioPromozione(?IscrizioneCorso $promossa): string
    {
        if ($promossa === null) {
            return '';
        }
        // Con gli scope correnti: un socio fuori dal perimetro di sede
        // dell'operatore non si nomina
        $promosso = Socio::query()->find($promossa->socio_id);
        $nome = $promosso instanceof Socio ? $promosso->nome_completo : 'Il primo in lista';

        return " {$nome} passa dalla lista d'attesa al corso.";
    }

    /**
     * Il corso chiede un certificato e quello del socio non è valido: lo si
     * segnala (senza bloccare) solo a chi vede i documenti, è un dato sanitario.
     */
    private function avvisoCertificato(Corso $corso, Socio $socio, Utente $operatore): ?string
    {
        if ($corso->certificato_richiesto === Corso::CERTIFICATO_NESSUNO || ! $operatore->can('documenti.view')) {
            return null;
        }

        $asd = $socio->associazione()->first()?->asd();
        if ($asd === null || ! $asd->attiva) {
            return null;
        }

        $certificati = app(CertificatiMedici::class);
        $documento = $certificati->documentoCorrente($socio);
        $stato = $certificati->valuta($socio, $documento, $asd);

        if (in_array($stato, CertificatiMedici::STATI_NON_VALIDI, true)) {
            return 'Il corso richiede il certificato medico. '.$certificati->descrizione($stato, $documento);
        }

        if ($corso->certificato_richiesto === 'agonistico'
            && $stato !== CertificatiMedici::STATO_ESENTE
            && $documento?->sottotipo !== 'agonistico') {
            return 'Il corso richiede il certificato agonistico: quello del socio non lo è.';
        }

        return null;
    }
}

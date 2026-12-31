<?php

namespace App\Http\Controllers\Eventi;

use App\Http\Controllers\Controller;
use App\Models\Evento;
use App\Models\PassaggioAuto;
use App\Models\Prenotazione;
use App\Models\RegolaConservazione;
use App\Models\Socio;
use App\Services\EventiVita\PassaggiAuto;
use App\Services\Prenotazioni\DatiPartecipanti;
use App\Services\Prenotazioni\FoglioAccompagnatore;
use App\Services\Prenotazioni\PosizionePartecipanti;
use App\Services\RegistroAttivita\Annota;
use App\Support\CellaSicura;
use App\Support\Media\TracciaGpx;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Che cosa chiedere a chi prenota (#291) ed elenco di chi partecipa. Serve il
 * permesso di modificare l'evento, non solo di vederlo: ci sono codici fiscali
 * e date di nascita anche di chi non è socio.
 */
class DatiPartecipantiController extends Controller
{
    /** Le richieste di indennizzo all'assicurazione si possono fare per due anni. */
    private const MESI_CONSERVAZIONE = 24;

    public function __construct(private readonly DatiPartecipanti $dati) {}

    public function show(Evento $evento, FoglioAccompagnatore $foglio): View
    {
        Gate::authorize('update', $evento);

        return view('eventi.dati-partecipanti', [
            'documentoPerso' => $this->dati->documentoPerso($evento),
            'evento' => $evento,
            'chiede' => $evento->datiPartecipanti(),
            'documenti' => $this->daLeggere($evento),
            'altreDate' => $evento->serie_id === null ? 0 : $this->altreDate($evento)->count(),
            'prenotazioni' => $this->prenotazioni($evento)->paginate(50),
            'posizioni' => Gate::allows('viewAny', Socio::class) ? $foglio->per($evento, true)['posizioni'] : null,
            'conAuto' => PassaggiAuto::attivi($evento->associazione) && PassaggioAuto::query()->where('evento_id', $evento->id)->exists(),
            'mesi' => RegolaConservazione::query()->where('associazione_id', $evento->associazione_id)->where('categoria', 'partecipanti_eventi')->value('mesi'),
        ]);
    }

    public function update(Request $request, Evento $evento): RedirectResponse
    {
        Gate::authorize('update', $evento);
        $dati = $request->validate([
            'presa_visione' => ['nullable', 'required_with:documento_id', 'string', 'max:2000'],
            'documento_id' => ['nullable', 'integer', Rule::in($this->daLeggere($evento)->pluck('id'))],
        ], ['presa_visione.required_with' => 'Scrivi che cosa deve confermare chi prenota: il documento da solo non basta.'], ['presa_visione' => 'testo da confermare', 'documento_id' => 'documento']);

        $scelte = [];
        foreach (['raccogli', 'codice_fiscale', 'data_nascita', 'contatto_emergenza', 'telefono'] as $campo) {
            $scelte[$campo] = $request->boolean($campo);
        }
        $evento->update(['dati_partecipanti' => $scelte + ['presa_visione' => $dati['presa_visione'] ?? null, 'documento_id' => isset($dati['documento_id']) ? (int) $dati['documento_id'] : null]]);

        $messaggio = $evento->chiedeDati() ? 'Salvato: chi prenota trova una pagina in più, prima di confermare.' : 'Salvato: chi prenota non deve scrivere altro.';
        if (($scelte['raccogli'] || $scelte['telefono']) && $this->preparaConservazione($evento)) {
            $messaggio .= ' I dati si potranno cancellare '.self::MESI_CONSERVAZIONE.' mesi dopo l\'evento: il tempo si cambia in «Conservazione dei dati».';
        }

        return redirect()->route('eventi.dati-partecipanti.show', $evento)->with('success', $messaggio);
    }

    /** Le stesse richieste, con il loro PDF, sulle altre date future della serie. */
    public function copia(Evento $evento): RedirectResponse
    {
        Gate::authorize('update', $evento);
        abort_if($evento->serie_id === null, 404);
        $regolamento = $evento->regolamento();
        $date = $this->altreDate($evento)->get();
        $date->each(fn (Evento $data) => Gate::authorize('update', $data));
        $indietro = redirect()->route('eventi.dati-partecipanti.show', $evento);
        $copie = [];
        if ($this->dati->documentoPerso($evento)) {
            return $indietro->with('error', 'Il file del documento da leggere non c\'è più: caricalo di nuovo e sceglilo qui, poi copia.');
        }
        if ($regolamento !== null) {
            // Prima si guardano tutte le date: se una non può riceverlo non se ne tocca nessuna
            $piene = [];
            foreach ($date as $data) {
                $presenti = $data->getMedia(Evento::COLLEZIONE_DOCUMENTI);
                $copie[$data->id] = $presenti->first(fn (Media $m): bool => $this->dati->uguali($m, $regolamento));
                if ($copie[$data->id] === null && $presenti->count() >= Evento::DOCUMENTI_MAX) {
                    $piene[] = $data->data_evento->format('d/m/Y');
                }
            }
            if ($piene !== []) {
                return $indietro->with('error', 'Nessuna data è stata cambiata: hanno già '.Evento::DOCUMENTI_MAX.' documenti e non c\'è posto per quello da leggere: '.implode(', ', $piene).'.');
            }
        }
        foreach ($date as $data) {
            $documento = $regolamento === null ? null : ($copie[$data->id] ?? $regolamento->copy($data, Evento::COLLEZIONE_DOCUMENTI, $regolamento->disk));
            $data->update(['dati_partecipanti' => ['documento_id' => $documento?->id] + $evento->datiPartecipanti()]);
        }

        return $indietro->with('success', 'Copiato sulle altre date: '.$date->count().'.');
    }

    public function export(Evento $evento, FoglioAccompagnatore $foglio): StreamedResponse
    {
        Gate::authorize('update', $evento);
        $righe = [];
        $prenotazioni = $this->prenotazioni($evento)->with(['account.socio' => fn ($q) => $q->withoutGlobalScope('sede'), 'socioTutelato' => fn ($q) => $q->withoutGlobalScope('sede')])->get();
        $vedeSoci = Gate::allows('viewAny', Socio::class);
        $schede = $foglio->visibili($prenotazioni->toBase()->whereNull('account_id')->pluck('socioTutelato')->filter()->values());
        $posizioni = PosizionePartecipanti::per($evento, $prenotazioni->toBase()->flatMap(fn (Prenotazione $p) => $p->partecipanti));
        foreach ($prenotazioni as $p) {
            // Senza account l'email è quella della scheda: solo di chi si può vedere
            $chi = $p->account_id !== null || $schede->has($p->socio_tutelato_id) ? $p->titolare() : null;
            $fisse = [$p->telefono, $this->conferma($p), $chi?->trashed() ? null : $chi?->email];
            foreach ($p->partecipanti as $c) {
                $righe[] = [$p->codice, $p->stato, $c->cognome, $c->nome, $c->codice_fiscale, $c->data_nascita?->format('d/m/Y'), $c->tariffa, ...$fisse, $posizioni->delNominativo($c)];
            }
            if ($p->partecipanti->isEmpty()) {
                $righe[] = [$p->codice, $p->stato, null, null, null, null, null, ...$fisse, $foglio->senzaNome($p, $posizioni)];
            }
        }
        // Come nel foglio: anche i soci iscritti dalla segreteria, senza ripetere chi ha già un posto a suo nome
        $nominativi = $prenotazioni->toBase()->whereIn('stato', [Prenotazione::STATO_CONFERMATA, Prenotazione::STATO_ACCONTO_PAGATO])->flatMap(fn (Prenotazione $p) => $p->partecipanti);
        $segreteria = $foglio->soloSegreteria($evento, $nominativi);
        $visibili = $foglio->visibili($segreteria);
        foreach ($segreteria as $s) {
            $righe[] = [null, 'iscritto dalla segreteria', $s->cognome, $s->nome, ...($visibili->has($s->id) ? [$s->codice_fiscale, $s->data_nascita?->format('d/m/Y'), null, $s->telefono] : [null, null, null, null]), null, null, $posizioni->delSocio($s)];
        }
        $testata = ['Prenotazione', 'Stato', 'Cognome', 'Nome', 'Codice fiscale', 'Data di nascita', 'Tariffa', 'Telefono', 'Presa visione', 'Email di chi ha prenotato', 'Posizione'];
        if (! $vedeSoci) {
            // Chi non vede i soci non deve scoprire da qui chi lo è
            [$testata, $righe] = [array_slice($testata, 0, -1), array_map(fn (array $r): array => array_slice($r, 0, -1), $righe)];
        }
        Annota::esportazione($evento, 'Dati dei partecipanti', count($righe), []);

        return response()->streamDownload(function () use ($righe, $testata): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ([$testata, ...$righe] as $riga) {
                fputcsv($out, CellaSicura::riga($riga), ';');
            }
            fclose($out);
        }, 'partecipanti-'.(Str::slug($evento->titolo) ?: 'evento').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Per chi guida l'uscita, da stampare. Il codice fiscale solo se lo si chiede. */
    public function foglio(Request $request, Evento $evento, FoglioAccompagnatore $foglio, PassaggiAuto $passaggi): Response
    {
        Gate::authorize('update', $evento);
        $righe = $foglio->per($evento, Gate::allows('viewAny', Socio::class));
        $conCf = $request->boolean('con_cf');
        $conEmergenza = $evento->datiPartecipanti()['contatto_emergenza'];
        // I telefoni di chi offre o prende un passaggio non ci sono: li vedono solo loro
        $auto = null;
        if ($request->boolean('con_auto') && PassaggiAuto::attivi($evento->associazione)) {
            $equipaggi = $passaggi->equipaggi($evento)->where('parte', true)->values();
            $aPiedi = $passaggi->aPiedi($evento);
            $auto = [
                'equipaggi' => $equipaggi,
                'aPiedi' => $aPiedi,
                // Come in «Passaggi in auto»: di chi è di altre sedi si dice solo che c'è
                'nomi' => Socio::query()->whereKey($equipaggi->flatMap(fn (array $e) => [$e['passaggio']->socio_id, ...$e['aBordo']->pluck('socio_id')])->merge($aPiedi)->unique()->values()->all())
                    ->get(['id', 'nome', 'cognome'])->pluck('nome_completo', 'id'),
            ];
        }
        Annota::esportazione($evento, 'Foglio accompagnatore', count($righe['confermati']) + count($righe['da_saldare']), ['codice fiscale' => $conCf] + ($conEmergenza ? ['contatti di emergenza' => true] : []) + ($auto === null ? [] : ['passaggi in auto' => true]));

        return Pdf::loadView('eventi.pdf.foglio-accompagnatore', [
            'evento' => $evento, 'foglio' => $righe, 'conCf' => $conCf, 'conNascita' => $evento->datiPartecipanti()['data_nascita'], 'conEmergenza' => $conEmergenza, 'auto' => $auto,
        ])->setPaper('a4', $conCf || $conEmergenza ? 'landscape' : 'portrait')->setOption('defaultFont', 'DejaVu Sans')
            ->download('accompagnatore-'.(Str::slug($evento->titolo) ?: 'evento').'.pdf');
    }

    /**
     * I PDF: una traccia GPS non è qualcosa di cui si conferma la lettura.
     *
     * @return Collection<int, Media>
     */
    private function daLeggere(Evento $evento): Collection
    {
        return $evento->getMedia(Evento::COLLEZIONE_DOCUMENTI)->toBase()->reject(fn (Media $m): bool => TracciaGpx::e($m))->values();
    }

    /**
     * Anche chi è in lista d'attesa; non chi ha annullato o lasciato scadere.
     *
     * @return Builder<Prenotazione>
     */
    private function prenotazioni(Evento $evento): Builder
    {
        return Prenotazione::query()->where('evento_id', $evento->id)->whereIn('stato', [...Prenotazione::STATI_ATTIVI, Prenotazione::STATO_LISTA_ATTESA])
            ->with(['partecipanti', 'account' => fn ($q) => $q->withTrashed()])->orderBy('created_at')->orderBy('id');
    }

    private function conferma(Prenotazione $prenotazione): ?string
    {
        $il = $prenotazione->presaVisioneIl();

        return $il === null ? null : $il.(filled($prenotazione->presa_visione['documento'] ?? null) ? ' ('.$prenotazione->presa_visione['documento'].')' : '');
    }

    /** @return Builder<Evento> */
    private function altreDate(Evento $evento): Builder
    {
        return Evento::query()->where('serie_id', $evento->serie_id)->whereKeyNot($evento->id)->where('data_evento', '>', OraItaliana::adesso());
    }

    /** La prima volta crea la regola che propone la cancellazione: poi decide chi cura la conservazione. */
    private function preparaConservazione(Evento $evento): bool
    {
        return RegolaConservazione::query()->firstOrCreate(
            ['associazione_id' => $evento->associazione_id, 'categoria' => 'partecipanti_eventi'],
            ['mesi' => self::MESI_CONSERVAZIONE],
        )->wasRecentlyCreated;
    }
}

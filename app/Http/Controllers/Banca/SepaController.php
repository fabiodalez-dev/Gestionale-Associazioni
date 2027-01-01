<?php

namespace App\Http\Controllers\Banca;

use App\Http\Controllers\Controller;
use App\Models\AddebitoSepa;
use App\Models\Associazione;
use App\Models\DistintaSepa;
use App\Models\MandatoSepa;
use App\Models\Socio;
use App\Models\Utente;
use App\Rules\Iban;
use App\Rules\IdentificativoCreditore;
use App\Services\RegistroAttivita\Annota;
use App\Services\Sepa\AddebitiSepa;
use App\Services\Sepa\FileSepa;
use App\Settings\SepaSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Addebiti SEPA delle quote: mandati dei soci, distinte per la banca, esiti.
 */
class SepaController extends Controller
{
    use AuthorizesRequests;

    /** Giorni minimi fra la distinta e l'addebito: la banca vuole il file in anticipo. */
    private const ANTICIPO = 3;

    public function __construct(private readonly AddebitiSepa $addebiti) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', DistintaSepa::class);

        $data = $this->data($request->query('addebito_il'));

        return view('sepa.index', [
            'data' => $data,
            'minimo' => OraItaliana::giorno()->addDays(self::ANTICIPO),
            'addebitabili' => $this->addebiti->addebitabili($data),
            'distinte' => DistintaSepa::query()->withCount(['addebiti', 'insoluti'])->withSum('insoluti', 'importo')->orderByDesc('addebito_il')->orderByDesc('created_at')->limit(50)->get(),
            'mandati' => MandatoSepa::query()->with('socio')->orderByRaw('revocato_il is not null')->orderByDesc('firmato_il')->paginate(25)->withQueryString(),
            'associazione' => $this->associazione(),
        ]);
    }

    public function mandato(Request $request): RedirectResponse
    {
        $this->authorize('create', MandatoSepa::class);

        $dati = $request->validate([
            'numero_socio' => ['required', 'string', 'max:50'],
            'intestatario' => ['required', 'string', 'max:70'],
            'iban' => ['required', 'string', 'max:42', new Iban],
            'firmato_il' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
        ]);
        $socio = Socio::query()->where('numero_socio', $dati['numero_socio'])->first();
        if ($socio === null) {
            return back()->withErrors(['numero_socio' => 'Nessun socio con questo numero.'])->withInput();
        }

        // Un socio ha un solo mandato attivo: il nuovo sostituisce il precedente
        MandatoSepa::query()->where('socio_id', $socio->id)->whereNull('revocato_il')->get()->each->update(['revocato_il' => OraItaliana::oggi()->toDateString()]);
        MandatoSepa::create([
            'socio_id' => $socio->id,
            'intestatario' => $dati['intestatario'],
            'iban' => strtoupper((string) preg_replace('/\s+/', '', $dati['iban'])),
            'riferimento' => 'M'.now()->format('ymd').strtoupper(Str::random(8)),
            'firmato_il' => $dati['firmato_il'],
        ]);

        return redirect()->route('sepa.index')->with('success', 'Mandato registrato. Conserva l\'originale firmato.');
    }

    public function revoca(MandatoSepa $mandato): RedirectResponse
    {
        $this->authorize('update', $mandato);

        $mandato->update(['revocato_il' => OraItaliana::oggi()->toDateString()]);

        return redirect()->route('sepa.index')->with('success', 'Mandato revocato.');
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', DistintaSepa::class);

        $dati = $request->validate([
            'addebito_il' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.OraItaliana::giorno()->addDays(self::ANTICIPO)->toDateString()],
            'quote' => ['required', 'array', 'max:2000'],
            'quote.*' => ['uuid'],
            'avvisa' => ['boolean'],
        ], ['quote.required' => 'Scegli almeno una quota.', 'addebito_il.after_or_equal' => 'La data di addebito deve essere almeno fra '.self::ANTICIPO.' giorni.']);

        $distinta = $this->addebiti->crea($this->associazione(), Carbon::parse($dati['addebito_il']), array_values($dati['quote']), $request->boolean('avvisa'));

        return redirect()->route('sepa.show', $distinta)->with('success', 'Distinta creata: scarica il file e caricalo sul sito della banca.');
    }

    public function show(DistintaSepa $distinta): View
    {
        $this->authorize('view', $distinta);

        return view('sepa.show', ['distinta' => $distinta, 'addebiti' => $distinta->addebiti()->with(['mandato', 'quota', 'distinta'])->orderBy('descrizione')->get()]);
    }

    public function file(DistintaSepa $distinta, FileSepa $file): Response|RedirectResponse
    {
        $this->authorize('update', $distinta);
        // Dopo la data il file è già in banca: si può solo rileggere
        if ($distinta->addebito_il->gt(OraItaliana::oggi()) && $distinta->addebiti()->with(['quota', 'mandato'])->get()->contains(fn (AddebitoSepa $a) => $a->daTogliere() !== null)) {
            return redirect()->route('sepa.show', $distinta)->withErrors(['distinta' => 'Prima togli gli addebiti segnalati qui sotto.']);
        }

        $xml = $file->genera($distinta, $this->associazione());
        Annota::esportazione($distinta, 'File SEPA per la banca', $distinta->addebiti()->count());

        return response($xml, 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => 'attachment; filename="sepa-'.$distinta->addebito_il->toDateString().'.xml"',
        ]);
    }

    public function togli(DistintaSepa $distinta): RedirectResponse
    {
        $this->authorize('update', $distinta);
        abort_unless($distinta->esito_il === null && $distinta->addebito_il->gt(OraItaliana::oggi()), 403, 'La distinta è già stata addebitata.');

        return $this->addebiti->togliSuperati($distinta)
            ? redirect()->route('sepa.show', $distinta)->with('success', 'Addebiti tolti: ora puoi scaricare il file.')
            : redirect()->route('sepa.index')->with('success', 'Non restava nessun addebito: la distinta è stata eliminata.');
    }

    public function contesta(Request $request, AddebitoSepa $addebito): RedirectResponse
    {
        $distinta = $addebito->distinta()->firstOrFail();
        $this->authorize('update', $distinta);

        $dati = $request->validate(['data' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$distinta->addebito_il->toDateString(), 'before_or_equal:'.OraItaliana::oggi()->toDateString()]]);
        /** @var Utente $utente */
        $utente = $request->user();
        $resta = $this->addebiti->contesta($addebito, $dati['data'], $utente);

        return redirect()->route('sepa.show', $distinta)->with('success', 'Restituzione registrata: la quota è di nuovo da pagare e la sua ricevuta è annullata.'
            .($resta === null ? '' : " Resta valida {$resta}: se il pagamento non arriva, decidi tu se toglierla."));
    }

    public function esito(Request $request, DistintaSepa $distinta): RedirectResponse
    {
        $this->authorize('update', $distinta);
        abort_if($distinta->addebito_il->gt(OraItaliana::oggi()), 403, 'L\'esito si registra dalla data di addebito.');

        $dati = $request->validate(['insoluti' => ['array'], 'insoluti.*' => ['uuid']]);
        /** @var Utente $utente */
        $utente = $request->user();
        $avvisi = $this->addebiti->registraEsito($distinta, array_values($dati['insoluti'] ?? []), $utente);

        $risposta = redirect()->route('sepa.show', $distinta)->with('success', 'Esito registrato.');

        return $avvisi === [] ? $risposta : $risposta->withErrors($avvisi);
    }

    public function destroy(DistintaSepa $distinta): RedirectResponse
    {
        $this->authorize('delete', $distinta);
        abort_if($distinta->esito_il !== null || $distinta->addebiti()->where('esito', '!=', AddebitoSepa::ESITO_IN_CORSO)->exists(), 403, 'Una distinta con l\'esito registrato non si elimina.');

        $distinta->delete();

        return redirect()->route('sepa.index')->with('success', 'Distinta eliminata. Se l\'avevi già caricata in banca, annullala anche lì.');
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);

        $dati = $request->validate([
            'creditore' => ['required', 'string', 'max:42', new IdentificativoCreditore],
            'iban' => ['required', 'string', 'max:42', new Iban],
            'versione' => ['required', Rule::in(array_keys(SepaSettings::VERSIONI))],
        ]);
        $associazione->sepa()->aggiorna($dati);
        $associazione->fatturazione()->aggiorna(['iban' => $dati['iban']]);

        return redirect()->route('sepa.index')->with('success', 'Dati per gli addebiti salvati.');
    }

    private function data(mixed $valore): Carbon
    {
        $minimo = OraItaliana::giorno()->addDays(self::ANTICIPO);
        $data = is_string($valore) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valore) === 1 ? Carbon::parse($valore) : OraItaliana::giorno()->addDays(15);

        return $data->lt($minimo) ? $minimo : $data;
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}

<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Struttura\ConfigurazioniController;
use App\Models\Associazione;
use App\Models\Lettera;
use App\Models\PresaVisione;
use App\Models\VersioneTesto;
use App\Services\Email\EmailService;
use App\Services\Lettere\LettereService;
use App\Services\Privacy\PreseVisione;
use App\Services\RegistroAttivita\Annota;
use App\Settings\TestiSettings;
use App\Support\CellaSicura;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Mews\Purifier\Facades\Purifier;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Registri privacy → Testi e prese visione: bozza, pubblicazione, avviso per
 * email o lettera, registro di chi ha confermato.
 */
class TestiController extends Controller
{
    use AuthorizesRequests;

    /** Oltre, la lettera rimanda al testo in segreteria: la colonna non lo conterrebbe. */
    private const TESTO_IN_LETTERA = 40000;

    public function __construct(private readonly PreseVisione $prese) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', VersioneTesto::class);

        return view('adempimenti.testi.index', [
            'tipi' => VersioneTesto::TIPI,
            'versioni' => VersioneTesto::query()->select(['id', 'associazione_id', 'tipo', 'numero', 'titolo', 'valida_dal', 'pubblicata_at', 'chiedi_presa_visione'])
                ->withCount('prese')->orderByRaw('CASE WHEN numero IS NULL THEN 0 ELSE 1 END')->orderByDesc('numero')->get()->groupBy('tipo'),
            'richiediConsensi' => $this->associazione($request)->impostazioni(TestiSettings::class)->richiedi_consensi,
        ]);
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        $this->authorize('create', VersioneTesto::class);
        $this->associazione($request)->impostazioni(TestiSettings::class)->aggiorna(['richiedi_consensi' => $request->boolean('richiedi_consensi')]);

        return redirect()->route('privacy-registri.testi')->with('success', 'Impostazioni salvate.');
    }

    /** Apre la bozza della versione nuova, partendo dal testo di oggi. */
    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', VersioneTesto::class);
        $tipo = $request->validate(['tipo' => ['required', Rule::in(array_keys(VersioneTesto::TIPI))]])['tipo'];
        $associazione = $this->associazione($request);

        $bozza = DB::transaction(function () use ($tipo, $associazione): VersioneTesto {
            Associazione::query()->lockForUpdate()->findOrFail($associazione->id);
            $ultima = VersioneTesto::query()->where('tipo', $tipo)->orderByDesc('numero')->first();

            return VersioneTesto::query()->where('tipo', $tipo)->whereNull('pubblicata_at')->first() ?? VersioneTesto::create([
                'associazione_id' => $associazione->id,
                'tipo' => $tipo,
                'titolo' => $ultima->titolo ?? VersioneTesto::TIPI[$tipo],
                'testo' => $ultima->testo ?? ($tipo === VersioneTesto::TIPO_INFORMATIVA ? $this->informativa($associazione) : null),
            ]);
        });

        return redirect()->route('privacy-registri.testi.show', $bozza);
    }

    public function show(Request $request, VersioneTesto $versione): View
    {
        $this->authorize('view', $versione);
        $corrente = $versione->corrente();
        $mancanti = $corrente && $versione->chiedi_presa_visione ? $this->prese->mancanti($versione)->paginate(50, pageName: 'mancanti')->withQueryString() : null;

        return view('adempimenti.testi.show', [
            'versione' => $versione,
            'tipo' => VersioneTesto::TIPI[$versione->tipo] ?? $versione->tipo,
            'puoSulSito' => $versione->tipo === VersioneTesto::TIPO_INFORMATIVA && $request->user()?->can('manageSettings', $this->associazione($request)),
            'sitoDiverso' => $this->sitoDiverso($versione, $this->associazione($request)),
            'corrente' => $corrente,
            'leggibile' => $corrente || $versione->leggibile(),
            'modi' => PresaVisione::MODI,
            'prese' => $versione->prese()->with(['socio' => fn ($q) => $q->withoutGlobalScopes()])->orderByDesc('confermata_at')->orderBy('id')->paginate(50, pageName: 'confermate')->withQueryString(),
            'mancanti' => $mancanti,
            'recapiti' => collect($mancanti?->items())->mapWithKeys(fn ($s): array => [$s->id => $this->prese->recapitoAttivo($s) !== null]),
        ]);
    }

    public function update(Request $request, VersioneTesto $versione): RedirectResponse
    {
        $this->authorize('update', $versione);
        $dati = $request->validate([
            'titolo' => ['required', 'string', 'max:200'],
            'testo' => ['nullable', 'string', 'max:500000'],
            'novita' => ['nullable', 'string', 'max:3000'],
            'valida_dal' => ['nullable', 'date'],
        ], [], ['novita' => 'cosa cambia', 'valida_dal' => 'in vigore dal']);
        $dati['testo'] = blank($dati['testo'] ?? null) ? null : Purifier::clean($dati['testo'], ['HTML.Allowed' => ConfigurazioniController::PRIVACY_HTML_ALLOWED]);
        $this->suBozza($versione, fn (VersioneTesto $v) => $v->update($dati));

        return redirect()->route('privacy-registri.testi.show', $versione)->with('success', 'Bozza salvata.');
    }

    public function pubblica(Request $request, VersioneTesto $versione): RedirectResponse
    {
        $this->authorize('update', $versione);
        $associazione = $this->associazione($request);
        // L'informativa del sito si cambia con lo stesso permesso della pagina Configurazioni
        $sulSito = $versione->tipo === VersioneTesto::TIPO_INFORMATIVA && $request->boolean('sul_sito');
        if ($sulSito) {
            $this->authorize('manageSettings', $associazione);
        }
        DB::transaction(function () use ($request, $versione, $associazione, $sulSito): void {
            // Il blocco mette in fila due pubblicazioni: i numeri non si ripetono
            Associazione::query()->lockForUpdate()->findOrFail($associazione->id);
            $this->suBozza($versione, function (VersioneTesto $v) use ($request, $associazione, $sulSito): void {
                if (blank(strip_tags((string) $v->testo))) {
                    throw ValidationException::withMessages(['testo' => 'Scrivi e salva il testo prima di pubblicarlo.']);
                }
                if ($sulSito && $v->nonAncoraInVigore()) {
                    throw ValidationException::withMessages(['testo' => 'L\'informativa del sito cambia appena pubblichi, ma questa vale da un giorno futuro: togli la spunta e aggiorna il sito quel giorno, da Configurazioni.']);
                }
                $v->update([
                    'numero' => 1 + (int) VersioneTesto::query()->where('tipo', $v->tipo)->max('numero'),
                    'pubblicata_at' => now(),
                    'valida_dal' => $v->valida_dal ?? now('Europe/Rome')->toDateString(),
                    'chiedi_presa_visione' => $request->boolean('chiedi_presa_visione'),
                ]);
                if ($sulSito) {
                    $associazione->update(['privacy_policy_html' => $v->testo]);
                }
            });
        });

        return redirect()->route('privacy-registri.testi.show', $versione)->with('success', 'Versione pubblicata: i soci la trovano nei loro documenti.');
    }

    public function avvisa(Request $request, VersioneTesto $versione, EmailService $email): RedirectResponse
    {
        $this->authorize('avvisa', $versione);
        if (! $email->isConfigured($this->associazione($request))) {
            return back()->with('error', 'Configura prima l\'invio delle email.');
        }
        $accodate = $this->prese->accoda($versione, ricorda: $request->boolean('ricorda'));
        Annota::invio($versione, 'Richiesta di presa visione', (int) $accodate);

        return $accodate === null
            ? back()->with('warning', 'Chi non ha confermato ha già ricevuto l\'avviso, o non riceve le email.')
            : back()->with('success', $accodate === 1 ? 'Un\'email accodata.' : $accodate.' email accodate: partono un po\' alla volta.');
    }

    /** Lettera per chi non ha confermato e non riceve le email. */
    public function lettera(Request $request, VersioneTesto $versione, LettereService $lettere): RedirectResponse
    {
        $this->authorize('update', $versione);
        $this->authorize('create', Lettera::class);
        abort_unless($versione->chiedi_presa_visione && $versione->corrente(), 404);
        $soci = $this->prese->mancanti($versione)->get()->filter(fn ($s): bool => $this->prese->recapitoAttivo($s) === null)->values();
        if ($soci->isEmpty()) {
            return back()->with('warning', 'Chi non ha ancora confermato riceve le email: la lettera non serve. Se qualcuno è arrivato dopo l\'avviso, mandaglielo da qui.');
        }
        $testo = trim(html_entity_decode(strip_tags((string) preg_replace('#<br\s*/?>|</(p|h\d|li|tr|div)>#i', "\n", (string) $versione->testo)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (strlen($testo) > self::TESTO_IN_LETTERA) {
            $testo = 'Il testo completo è disponibile in segreteria.';
        }
        $lettera = $lettere->crea(
            $this->associazione($request), mb_substr('Presa visione: '.$versione->titolo, 0, 200),
            "Gentile {NOME} {COGNOME},\n\nti chiediamo di leggere questo testo e di restituirci la lettera firmata. La firma dice solo che l'hai letto: non è un consenso.\n\n"
                ."{$versione->titolo}, versione {$versione->numero}, in vigore dal {$versione->valida_dal?->format('d/m/Y')}\n\n{$testo}\n\n"
                ."Per presa visione (per un minorenne firma chi ne ha la tutela)\nData ____________  Firma ______________________________\n\nCordiali saluti\n{NOME_ASSOCIAZIONE}",
            $soci, false, $request->user()?->id,
        );

        return redirect()->route('lettere.show', $lettera)->with('success', 'Lettera pronta: scarica i PDF.');
    }

    /** Registra la firma tornata su carta. */
    public function carta(Request $request, VersioneTesto $versione): RedirectResponse
    {
        $this->authorize('update', $versione);
        abort_unless($versione->chiedi_presa_visione && $versione->corrente(), 404);
        $id = $request->validate(['socio_id' => ['required', 'uuid']])['socio_id'];
        $socio = $this->prese->mancanti($versione)->whereKey($id)->first();
        if ($socio === null) {
            return back()->with('warning', 'Per questo socio la conferma c\'è già o non serve.');
        }
        $this->prese->conferma($versione, $socio, [
            'modo' => 'carta', 'registrata_da' => $request->user()?->id,
            'confermata_da' => $socio->isMinorenne() ? ($socio->tutore_nome ?: 'Tutore').' (per '.$socio->nome_completo.')' : $socio->nome_completo,
        ]);

        return back()->with('success', 'Firma su carta registrata.');
    }

    public function esporta(VersioneTesto $versione): StreamedResponse
    {
        $this->authorize('view', $versione);
        abort_if($versione->pubblicata_at === null, 404);

        Annota::esportazione($versione, 'Elenco delle prese visione');

        return response()->streamDownload(function () use ($versione): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            $scrivi = fn (array $riga) => fputcsv($out, CellaSicura::riga($riga), ';', '"', '');
            $scrivi(['Testo', 'Versione', 'Numero socio', 'Socio', 'Stato', 'Confermata il', 'Da', 'Come']);
            $testo = [$versione->titolo, $versione->numero];
            foreach ($versione->prese()->with(['socio' => fn ($q) => $q->withoutGlobalScopes()])->orderBy('confermata_at')->orderBy('id')->lazy(500) as $p) {
                $scrivi([...$testo, $p->socio?->numero_socio, $p->socio?->nome_completo, 'Confermata', $p->confermata_at->timezone('Europe/Rome')->format('d/m/Y H:i'), $p->confermata_da, PresaVisione::MODI[$p->modo] ?? $p->modo]);
            }
            if ($versione->chiedi_presa_visione && $versione->corrente()) {
                foreach ($this->prese->mancanti($versione)->lazy(500) as $s) {
                    $scrivi([...$testo, $s->numero_socio, $s->nome_completo, 'Manca', '', '', '']);
                }
            }
            fclose($out);
        }, "prese-visione-{$versione->tipo}-{$versione->numero}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function destroy(VersioneTesto $versione): RedirectResponse
    {
        $this->authorize('delete', $versione);
        $this->suBozza($versione, fn (VersioneTesto $v) => $v->delete());

        return redirect()->route('privacy-registri.testi')->with('success', 'Bozza eliminata.');
    }

    /** @param  callable(VersioneTesto): mixed  $azione */
    private function suBozza(VersioneTesto $versione, callable $azione): void
    {
        DB::transaction(function () use ($versione, $azione): void {
            $bozza = VersioneTesto::query()->lockForUpdate()->findOrFail($versione->id);
            if ($bozza->pubblicata_at !== null) {
                throw ValidationException::withMessages(['testo' => 'Questa versione è già pubblicata e non si modifica più: fanne una nuova.']);
            }
            $azione($bozza);
        });
    }

    /** L'informativa del sito non è più quella dell'ultima versione: pubblicando «anche sul sito» si perderebbe. */
    private function sitoDiverso(VersioneTesto $bozza, Associazione $associazione): bool
    {
        if ($bozza->pubblicata_at !== null || $bozza->tipo !== VersioneTesto::TIPO_INFORMATIVA || blank($associazione->privacy_policy_html)) {
            return false;
        }
        $ultima = VersioneTesto::query()->where('tipo', $bozza->tipo)->whereNotNull('numero')->orderByDesc('numero')->value('testo');
        $sito = $this->informativa($associazione);

        return $ultima !== null && $sito !== $ultima && $sito !== $bozza->testo;
    }

    private function informativa(Associazione $associazione): string
    {
        return Purifier::clean($associazione->privacy_policy_html ?: view('privacy.informativa-predefinita', ['associazione' => $associazione])->render(), ['HTML.Allowed' => ConfigurazioniController::PRIVACY_HTML_ALLOWED]);
    }

    private function associazione(Request $request): Associazione
    {
        return Associazione::query()->findOrFail(session('associazione_id') ?? $request->user()?->associazione_id);
    }
}

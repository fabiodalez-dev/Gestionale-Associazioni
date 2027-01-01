<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\ManifestazioneSorte;
use App\Models\RaccoltaFondi;
use App\Services\Struttura\LogoAssociazione;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Lotterie, tombole e pesche: dati, limiti, documenti e registro dei biglietti. */
class ManifestazioneSorteController extends Controller
{
    use AuthorizesRequests;

    /** Cinque campi per riga: resta sotto i 1000 campi che PHP accetta di base. */
    private const MASSIMO_BLOCCHETTI = 190;

    public function index(): View
    {
        $this->authorize('viewAny', ManifestazioneSorte::class);

        return view('economia.sorte.index', ['manifestazioni' => ManifestazioneSorte::query()->orderByDesc('estrazione_il')->paginate(25)]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', ManifestazioneSorte::class);
        $dati = $request->validate($this->regoleBase() + ['crea_raccolta' => ['boolean']], [], $this->nomi());

        $manifestazione = DB::transaction(function () use ($request, $dati): ManifestazioneSorte {
            $raccolta = null;
            if ($request->boolean('crea_raccolta')) {
                $this->authorize('create', RaccoltaFondi::class);
                $giorno = substr($dati['estrazione_il'], 0, 10);
                $raccolta = RaccoltaFondi::query()->create(['nome' => $dati['nome'], 'dal' => min($giorno, OraItaliana::oggi()->toDateString()), 'al' => $giorno, 'luogo' => mb_substr($dati['luogo'], 0, 150)]);
            }
            unset($dati['crea_raccolta']);

            return ManifestazioneSorte::query()->create($dati + ['raccolta_id' => $raccolta?->id]);
        });

        return redirect()->route('sorte.show', $manifestazione)->with('success', 'Creata. Completa i dati per avere i documenti.');
    }

    public function show(ManifestazioneSorte $manifestazione): View
    {
        $this->authorize('view', $manifestazione);

        return view('economia.sorte.show', [
            'm' => $manifestazione,
            'raccolte' => RaccoltaFondi::query()->orderByDesc('dal')->limit(100)->get(['id', 'nome', 'dal']),
        ]);
    }

    public function update(Request $request, ManifestazioneSorte $manifestazione): RedirectResponse
    {
        $this->authorize('update', $manifestazione);
        // PHP taglia i moduli troppo lunghi senza dirlo: l'ultimo campo prova che sono arrivati tutti
        if (! $request->has('fine')) {
            throw ValidationException::withMessages(['fine' => 'Le righe sono troppe per questo server e non è stato salvato nulla. Unisci qualche riga.']);
        }
        $dati = $request->input('sezione') === 'registro' ? $this->registro($request, $manifestazione) : $this->dati($request, $manifestazione);

        $avviso = DB::transaction(function () use ($manifestazione, $dati): string {
            $prima = $manifestazione->estrazione_il->toDateString();
            $manifestazione->update($dati);
            $dopo = $manifestazione->estrazione_il->toDateString();
            $raccolta = $manifestazione->raccolta()->first();
            // La raccolta nata con la manifestazione segue la data; se è stata cambiata a mano resta com'è
            if ($prima === $dopo || $raccolta === null || $raccolta->depositata_il !== null || $raccolta->al->toDateString() !== $prima) {
                return '';
            }
            $raccolta->update(['al' => $dopo, 'dal' => min($raccolta->dal->toDateString(), $dopo)]);

            return ' La raccolta fondi ora finisce il '.$raccolta->al->format('d/m/Y').'.';
        });

        return redirect()->route('sorte.show', $manifestazione)->with('success', 'Salvata.'.$avviso);
    }

    /** @return array<string, mixed> */
    private function registro(Request $request, ManifestazioneSorte $manifestazione): array
    {
        $request->merge(['blocchetti' => $this->piene($request, 'blocchetti', ['serie', 'dal', 'al', 'a_chi', 'resi'])]);
        $dati = $request->validate([
            'blocchetti' => ['array', 'max:'.self::MASSIMO_BLOCCHETTI],
            'blocchetti.*.serie' => ['nullable', 'string', 'max:20'],
            'blocchetti.*.dal' => ['required', 'integer', 'min:1', 'max:1000000'],
            'blocchetti.*.al' => ['required', 'integer', 'min:1', 'max:1000000', 'gte:blocchetti.*.dal'],
            'blocchetti.*.a_chi' => ['nullable', 'string', 'max:150'],
            'blocchetti.*.resi' => ['nullable', 'integer', 'min:0'],
        ], [], $this->nomi());

        return ['blocchetti' => $this->blocchetti($dati['blocchetti'] ?? [], $manifestazione->biglietti)];
    }

    /** @return array<string, mixed> */
    private function dati(Request $request, ManifestazioneSorte $manifestazione): array
    {
        // Le righe lasciate vuote non contano
        $request->merge(['premi' => $this->piene($request, 'premi', ['descrizione', 'valore', 'vincente'])]);
        $dati = $request->validate($this->regoleBase() + [
            'raccolta_id' => ['nullable', 'uuid', Rule::exists('raccolte_fondi', 'id')->where('associazione_id', $manifestazione->associazione_id)],
            'finalita' => ['nullable', 'string', 'max:500'],
            'biglietti' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'prezzo' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:100000'],
            'serie' => ['nullable', 'string', 'max:100'],
            'esposizione' => ['nullable', 'string', 'max:255'],
            'consegna' => ['nullable', 'string', 'max:255'],
            'premi' => ['array', 'max:300'],
            'premi.*.descrizione' => ['required', 'string', 'max:255'],
            'premi.*.valore' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:1000000'],
            'premi.*.vincente' => ['nullable', 'string', 'max:50'],
            'cauzione_scade_il' => ['nullable', 'date_format:Y-m-d'],
            'monopoli_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'comunicata_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'invenduti' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'incaricato' => ['nullable', 'string', 'max:200'],
            'premi_consegnati_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
        ], [], $this->nomi());
        // Il registro già scritto deve stare nel nuovo numero di biglietti
        $this->blocchetti($manifestazione->blocchetti ?? [], isset($dati['biglietti']) ? (int) $dati['biglietti'] : null);

        return ['premi' => array_values($dati['premi'] ?? [])] + $dati;
    }

    public function destroy(ManifestazioneSorte $manifestazione): RedirectResponse
    {
        $this->authorize('delete', $manifestazione);
        $manifestazione->delete();

        return redirect()->route('sorte.index')->with('success', 'Eliminata. La raccolta fondi e i movimenti restano.');
    }

    public function pdf(ManifestazioneSorte $manifestazione, string $documento): Response
    {
        $this->authorize('view', $manifestazione);
        abort_unless(in_array($manifestazione->tipo, ManifestazioneSorte::DOCUMENTI[$documento][1] ?? [], true), 404);
        $associazione = Associazione::query()->findOrFail($manifestazione->associazione_id);

        return Pdf::loadView('economia.sorte.pdf.'.$documento, [
            'm' => $manifestazione,
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->download($documento.'-'.$manifestazione->estrazione_il->format('Y-m-d').'.pdf');
    }

    /** @return array<string, list<mixed>> */
    private function regoleBase(): array
    {
        return [
            'tipo' => ['required', Rule::in(array_keys(ManifestazioneSorte::TIPI))],
            'nome' => ['required', 'string', 'max:150'],
            'estrazione_il' => ['required', 'date_format:Y-m-d\TH:i', 'after:2000-01-01', 'before:2100-01-01'],
            'luogo' => ['required', 'string', 'max:200'],
            'comune' => ['required', 'string', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    private function nomi(): array
    {
        return [
            'estrazione_il' => 'data dell\'estrazione', 'finalita' => 'finalità', 'cauzione_scade_il' => 'scadenza della cauzione', 'comunicata_il' => 'data della comunicazione', 'monopoli_il' => 'data della comunicazione ai Monopoli',
            'premi_consegnati_il' => 'data di consegna dei premi', 'premi.*.descrizione' => 'premio', 'premi.*.valore' => 'valore del premio',
            'blocchetti.*.dal' => 'primo numero', 'blocchetti.*.al' => 'ultimo numero', 'blocchetti.*.resi' => 'biglietti resi',
        ];
    }

    /**
     * @param  list<string>  $campi
     * @return list<array<string, mixed>>
     */
    private function piene(Request $request, string $nome, array $campi): array
    {
        $righe = array_filter((array) $request->input($nome, []), is_array(...));

        return array_values(array_filter(
            array_map(fn (array $riga): array => array_intersect_key($riga, array_flip($campi)), $righe),
            fn (array $riga): bool => array_filter($riga, filled(...)) !== [],
        ));
    }

    /**
     * I blocchetti in ordine: in ogni serie un numero sta in un blocchetto solo.
     *
     * @param  array<int, array<string, mixed>>  $righe
     * @return list<array{serie: string|null, dal: int, al: int, a_chi: string|null, resi: int}>
     */
    private function blocchetti(array $righe, ?int $biglietti): array
    {
        $blocchetti = array_map(fn (array $r): array => ['serie' => filled($r['serie'] ?? null) ? mb_strtoupper(trim((string) $r['serie'])) : null, 'dal' => (int) $r['dal'], 'al' => (int) $r['al'], 'a_chi' => $r['a_chi'] ?? null, 'resi' => (int) ($r['resi'] ?? 0)], array_values($righe));
        usort($blocchetti, fn (array $a, array $b): int => [(string) $a['serie'], $a['dal']] <=> [(string) $b['serie'], $b['dal']]);
        $ultimi = [];
        $totale = 0;
        foreach ($blocchetti as $b) {
            $serie = (string) $b['serie'];
            $totale += $b['al'] - $b['dal'] + 1;
            $errore = match (true) {
                $b['dal'] <= ($ultimi[$serie] ?? 0) => 'è già in un altro blocchetto',
                $biglietti !== null && ($totale > $biglietti || ($serie === '' && $b['al'] > $biglietti)) => "supera i {$biglietti} biglietti emessi",
                $b['resi'] > $b['al'] - $b['dal'] + 1 => 'ha più resi che biglietti',
                default => null,
            };
            if ($errore !== null) {
                throw ValidationException::withMessages(['blocchetti' => 'Il blocchetto '.($serie === '' ? '' : $serie.' ')."{$b['dal']}–{$b['al']} {$errore}."]);
            }
            $ultimi[$serie] = $b['al'];
        }

        return $blocchetti;
    }
}

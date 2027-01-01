<?php

namespace App\Http\Controllers\Fatture;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\ContattoEsterno;
use App\Models\FatturaRicevuta;
use App\Rules\Iban;
use App\Services\Fatture\FattureService;
use App\Services\Fatture\LetturaFattura;
use App\Support\OraItaliana;
use Closure;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Fatture dei fornitori: inserimento a mano o dal file XML, scadenza,
 * pagamento in prima nota.
 */
class FatturaRicevutaController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private FattureService $fatture) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', FatturaRicevuta::class);

        $anno = (int) $request->query('anno', (string) OraItaliana::oggi()->year);
        $daPagare = $request->boolean('da_pagare');

        return view('fatture.ricevute', [
            'fatture' => FatturaRicevuta::query()->with(['contattoEsterno', 'bonificoInCorso.distinta'])->withCount('media')
                ->when($daPagare, fn ($q) => $q->whereNull('pagata_il')->orderBy('scadenza'), fn ($q) => $q->whereYear('data', $anno)->orderByDesc('data'))
                ->paginate(25)->withQueryString(),
            'anno' => $anno,
            'daPagare' => $daPagare,
            'totaleDaPagare' => (float) FatturaRicevuta::query()->whereNull('pagata_il')->where('tipo', '!=', FatturaRicevuta::TIPO_NOTA_CREDITO)->toBase()->sum(DB::raw('totale - ritenuta')),
            'categorie' => CategoriaMovimento::query()->orderBy('nome')->get(['id', 'nome', 'tipo']),
            'fornitori' => ContattoEsterno::query()->orderBy('nome')->pluck('nome', 'id'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', FatturaRicevuta::class);

        $dati = $this->valida($request);
        if ($this->doppia($dati['fornitore'], $dati['numero'], $dati['data'])) {
            throw ValidationException::withMessages(['numero' => 'Questa fattura è già registrata.']);
        }
        FatturaRicevuta::create($dati);

        return redirect()->route('fatture-ricevute.index')->with('success', 'Fattura registrata.');
    }

    public function importa(Request $request, LetturaFattura $lettura): RedirectResponse
    {
        $this->authorize('create', FatturaRicevuta::class);

        $request->validate([
            'file' => ['required', 'array', 'max:'.self::fileAllaVolta()],
            'file.*' => ['file', 'max:5120', 'extensions:xml,p7m'],
        ], ['file.*.extensions' => 'Carica file .xml o .p7m.']);

        $associazione = Associazione::query()->findOrFail((string) session('associazione_id'));
        $nostri = array_filter([self::codice($associazione->partita_iva), self::codice($associazione->codice_fiscale)]);
        $nuove = 0;
        $scartate = [];
        $daControllare = [];

        foreach ($request->file('file') as $file) {
            $nome = $file->getClientOriginalName();
            try {
                $letta = $lettura->leggi((string) $file->get());
            } catch (InvalidArgumentException $e) {
                $scartate[] = $nome.': '.$e->getMessage();

                continue;
            }
            if ($nostri === [] || array_intersect($nostri, array_map(self::codice(...), $letta['committente'])) === []) {
                $scartate[] = $nome.": non è intestata all'associazione (controlla partita IVA e codice fiscale nelle configurazioni).";

                continue;
            }

            $contatto = $this->fornitore($request, $letta['fornitore']);
            foreach ($letta['fatture'] as $fattura) {
                if ($this->doppia($letta['fornitore']['nome'], $fattura['numero'], $fattura['data'])) {
                    $scartate[] = $nome.': fattura '.$fattura['numero'].' già registrata.';

                    continue;
                }
                // Stesso limite del modulo a mano
                if ((float) $fattura['ritenuta'] > 0 && (float) $fattura['ritenuta'] >= (float) $fattura['totale']) {
                    $scartate[] = $nome.': fattura '.$fattura['numero'].': la ritenuta non può raggiungere il totale.';

                    continue;
                }
                $nuova = FatturaRicevuta::create(['fornitore' => $letta['fornitore']['nome'], 'contatto_esterno_id' => $contatto?->id] + $fattura);
                $nuove++;
                foreach ($nuova->avvisiPagamento() as $avviso) {
                    $daControllare[] = 'Fattura '.$nuova->numero.' di '.$nuova->fornitore.'. '.$avviso;
                }
            }
        }

        $risposta = redirect()->route('fatture-ricevute.index');
        // PHP scarta i file oltre il limite senza dirlo: a limite pieno si avvisa
        if (count($request->file('file')) === self::fileAllaVolta()) {
            $daControllare[] = 'Sono arrivati '.self::fileAllaVolta().' file, il massimo per volta: se ne avevi scelti di più, carica anche gli altri.';
        }
        if ($daControllare !== []) {
            $risposta->with('warning', implode(' ', $daControllare));
        }
        if ($nuove > 0) {
            $risposta->with('success', $nuove === 1 ? 'Una fattura registrata.' : $nuove.' fatture registrate.');
        }

        return $scartate === [] ? $risposta : $risposta->withErrors($scartate);
    }

    public function update(Request $request, FatturaRicevuta $fattura): RedirectResponse
    {
        $this->authorize('update', $fattura);
        $messaggio = 'Una fattura pagata non si modifica: annulla prima il pagamento.';
        abort_if($fattura->pagata_il !== null, 403, $messaggio);
        $fattura->fermaSeInDistinta('fattura');

        $dati = $this->valida($request);
        if ($this->doppia($dati['fornitore'], $dati['numero'], $dati['data'], $fattura)) {
            throw ValidationException::withMessages(['numero' => 'Questa fattura è già registrata.']);
        }
        $this->seAperta($fattura, $messaggio, fn (FatturaRicevuta $f) => $f->update($dati));

        return redirect()->route('fatture-ricevute.index')->with('success', 'Fattura aggiornata.');
    }

    public function destroy(FatturaRicevuta $fattura): RedirectResponse
    {
        $this->authorize('delete', $fattura);
        $this->seAperta($fattura, 'Una fattura pagata non si elimina: annulla prima il pagamento.', fn (FatturaRicevuta $f) => $f->delete());

        return redirect()->route('fatture-ricevute.index')->with('success', 'Fattura eliminata.');
    }

    /**
     * Riletta e bloccata: intanto può essere stata pagata o finita in una
     * distinta di bonifici, che ne ha copiato IBAN e importo.
     *
     * @param  Closure(FatturaRicevuta): mixed  $azione
     */
    private function seAperta(FatturaRicevuta $fattura, string $pagata, Closure $azione): void
    {
        DB::transaction(function () use ($fattura, $pagata, $azione): void {
            $bloccata = FatturaRicevuta::query()->lockForUpdate()->findOrFail($fattura->id);
            abort_if($bloccata->pagata_il !== null, 403, $pagata);
            $bloccata->fermaSeInDistinta('fattura');
            $azione($bloccata);
        });
    }

    public function paga(Request $request, FatturaRicevuta $fattura): RedirectResponse
    {
        $this->authorize('update', $fattura);

        $dati = $request->validate([
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'metodo' => ['nullable', 'string', 'max:50'],
            'categoria_id' => ['nullable', 'uuid'],
            'conto_confermato' => ['boolean'],
        ]);
        $this->fatture->paga($fattura, $dati['data'], $dati['metodo'] ?? null, $dati['categoria_id'] ?? null, $request->user()?->id, contoConfermato: $request->boolean('conto_confermato'));

        return redirect()->route('fatture-ricevute.index')->with('success', 'Pagamento registrato in prima nota.');
    }

    public function annullaPagamento(FatturaRicevuta $fattura): RedirectResponse
    {
        $this->authorize('update', $fattura);

        $this->fatture->annullaPagamento($fattura);

        return redirect()->route('fatture-ricevute.index')->with('success', 'Pagamento annullato e movimento tolto dalla prima nota.');
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request): array
    {
        $dati = $request->validate([
            'fornitore' => ['required', 'string', 'max:200'],
            'contatto_esterno_id' => ['nullable', 'uuid', Rule::exists('contatti_esterni', 'id')->where('associazione_id', (string) session('associazione_id'))],
            'numero' => ['required', 'string', 'max:50'],
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'scadenza' => ['nullable', 'date_format:Y-m-d'],
            'descrizione' => ['nullable', 'string', 'max:255'],
            'imposta' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'lt:totale'],
            'totale' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999'],
            'ritenuta' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'lt:totale'],
            'iban' => ['nullable', 'string', 'max:42', new Iban],
            'modalita_pagamento' => ['nullable', Rule::in(array_keys(FatturaRicevuta::MODALITA))],
            'pagamento_diverso' => ['boolean'],
        ]);

        return ['imposta' => $dati['imposta'] ?? 0, 'ritenuta' => $dati['ritenuta'] ?? 0, 'iban' => Iban::pulito($dati['iban'] ?? null), 'pagamento_diverso' => $request->boolean('pagamento_diverso')] + $dati;
    }

    private function doppia(string $fornitore, string $numero, string $data, ?FatturaRicevuta $tranne = null): bool
    {
        return FatturaRicevuta::query()->where('fornitore', $fornitore)->where('numero', $numero)->whereDate('data', $data)
            ->when($tranne, fn ($q) => $q->whereKeyNot($tranne->id))->exists();
    }

    /**
     * Contatto del fornitore: quello con la stessa partita IVA o codice
     * fiscale, altrimenti nuovo se l'utente può creare contatti.
     *
     * @param  array{nome: string, partita_iva: string|null, codice_fiscale: string|null, indirizzo: string|null, cap: string|null, comune: string|null, provincia: string|null, nazione: string}  $dati
     */
    private function fornitore(Request $request, array $dati): ?ContattoEsterno
    {
        foreach (['partita_iva', 'codice_fiscale'] as $campo) {
            if ($dati[$campo] !== null && ($contatto = ContattoEsterno::query()->where($campo, $dati[$campo])->first()) !== null) {
                return $contatto;
            }
        }

        return $request->user()?->can('create', ContattoEsterno::class)
            ? ContattoEsterno::create(['tipo' => ContattoEsterno::TIPO_FORNITORE] + $dati)
            : null;
    }

    /** File accettati in un caricamento, secondo la configurazione di PHP. */
    public static function fileAllaVolta(): int
    {
        return min(50, max(1, (int) ini_get('max_file_uploads') ?: 20));
    }

    private static function codice(?string $valore): string
    {
        return (string) preg_replace('/^IT(?=\d{11}$)/', '', strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $valore)));
    }
}

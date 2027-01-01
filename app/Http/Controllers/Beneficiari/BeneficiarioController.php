<?php

namespace App\Http\Controllers\Beneficiari;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Beneficiario;
use App\Models\Utente;
use App\Services\Struttura\LogoAssociazione;
use App\Settings\BeneficiariSettings;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Schede dei beneficiari e tessera per il ritiro. */
class BeneficiarioController extends Controller
{
    use AuthorizesRequests;

    private const PER_PAGINA = 50;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Beneficiario::class);
        $request->validate(['q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $cerca = mb_strtolower(trim((string) $request->query('q')));
        $chiusi = $request->boolean('chiusi');

        // I nomi sono cifrati: si cerca dopo averli letti
        $trovati = Beneficiario::query()->when(! $chiusi, fn ($q) => $q->whereNull('chiuso_il'))->withMax('interventi', 'data')->orderBy('codice')->get()
            ->filter(fn (Beneficiario $b): bool => $cerca === '' || str_contains(mb_strtolower($b->codice.' '.($b->dati['nome'] ?? '')), $cerca))->values();
        $pagina = LengthAwarePaginator::resolveCurrentPage();
        $this->annota('elenco', null, 'consultato', 'Elenco dei beneficiari aperto');

        return view('beneficiari.index', [
            'beneficiari' => new LengthAwarePaginator($trovati->forPage($pagina, self::PER_PAGINA)->values(), $trovati->count(), self::PER_PAGINA, $pagina, ['path' => $request->url(), 'query' => $request->query()]),
            'cerca' => (string) $request->query('q'),
            'chiusi' => $chiusi,
            'soloCodice' => $this->soloCodice(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Beneficiario::class);

        return view('beneficiari.edit', ['beneficiario' => new Beneficiario(['tipo' => 'persona', 'componenti' => 1]), 'interventi' => collect(), 'soloCodice' => $this->soloCodice()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Beneficiario::class);
        $dati = $this->valida($request, null);
        $associazioneId = (string) session('associazione_id');
        $beneficiario = DB::transaction(function () use ($dati, $associazioneId, $request): Beneficiario {
            Associazione::query()->whereKey($associazioneId)->lockForUpdate()->firstOrFail();

            return Beneficiario::query()->create($dati + [
                'associazione_id' => $associazioneId,
                'codice' => Beneficiario::prossimoCodice($associazioneId),
                'registrato_da' => (string) $request->user()?->nome_completo,
            ]);
        });
        $this->annota($beneficiario->id, $beneficiario, 'creato', 'Beneficiario registrato', false);

        return redirect()->route('beneficiari.edit', $beneficiario)->with('success', 'Registrato con il codice '.$beneficiario->codice.'.');
    }

    public function edit(Beneficiario $beneficiario): View
    {
        $this->authorize('view', $beneficiario);
        $this->annota($beneficiario->id, $beneficiario, 'consultato', 'Scheda di un beneficiario aperta');

        return view('beneficiari.edit', [
            'beneficiario' => $beneficiario,
            'interventi' => $beneficiario->interventi()->with(['tipo', 'progetto', 'socio' => fn ($q) => $q->withTrashed()])->orderByDesc('data')->orderByDesc('created_at')->limit(100)->get(),
            'soloCodice' => $this->soloCodice(),
        ]);
    }

    public function update(Request $request, Beneficiario $beneficiario): RedirectResponse
    {
        $this->authorize('update', $beneficiario);
        abort_if($beneficiario->ridotto_il !== null, 409, 'I dati di questa scheda sono stati cancellati: registra una scheda nuova.');
        $beneficiario->update($this->valida($request, $beneficiario));
        $this->annota($beneficiario->id, $beneficiario, 'modificato', 'Scheda di un beneficiario modificata', false);

        return redirect()->route('beneficiari.edit', $beneficiario)->with('success', 'Scheda salvata.');
    }

    /** Toglie i dati della persona. La riga vuota resta: il suo codice, magari già stampato, non passa a un altro. */
    public function destroy(Beneficiario $beneficiario): RedirectResponse
    {
        $this->authorize('delete', $beneficiario);
        $this->annota($beneficiario->id, $beneficiario, 'eliminato', 'Dati di un beneficiario cancellati', false);
        $beneficiario->riduci();

        return redirect()->route('beneficiari.index')->with('success', 'Dati di '.$beneficiario->codice.' cancellati. Gli eventuali servizi restano nei conteggi, senza la persona.');
    }

    /** Tessera nuova da stampare: sopra c'è solo il codice. */
    public function tessera(Beneficiario $beneficiario): Response
    {
        $this->authorize('update', $beneficiario);
        abort_if($beneficiario->chiuso_il !== null, 409, 'La scheda è chiusa.');
        $beneficiario->nuovaTessera();
        $this->annota($beneficiario->id, $beneficiario, 'tessera', 'Tessera di un beneficiario creata', false);
        $associazione = Associazione::query()->findOrFail((string) session('associazione_id'));

        return Pdf::loadView('beneficiari.tessera-pdf', [
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:36px; width:auto;'),
            'beneficiario' => $beneficiario,
            'qr' => (string) (new QRCode(new QROptions(['outputInterface' => QRGdImagePNG::class, 'outputBase64' => true, 'scale' => 5])))->render(route('beneficiari.ritiro', $beneficiario->token)),
        ])->setOption('isRemoteEnabled', false)->setPaper([0, 0, 242.65, 153.07])->download('tessera-'.$beneficiario->codice.'.pdf');
    }

    /** @return array<string, mixed> */
    private function valida(Request $request, ?Beneficiario $beneficiario): array
    {
        $dati = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(Beneficiario::TIPI))],
            'componenti' => ['required', 'integer', 'between:1,50'],
            'nome' => ['nullable', 'string', 'max:200'],
            'recapito' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
            'informativa_il' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'chiuso_il' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
        ], [], ['informativa_il' => 'data dell\'informativa', 'chiuso_il' => 'data di chiusura']);
        $riga = ['tipo' => $dati['tipo'], 'componenti' => $dati['tipo'] === 'persona' ? 1 : (int) $dati['componenti'], 'chiuso_il' => $dati['chiuso_il'] ?? null];
        if ($this->soloCodice()) {
            // I nomi scritti prima di scegliere «solo codice» non si toccano da qui
            return $riga;
        }
        $persona = array_filter(['nome' => $dati['nome'] ?? null, 'recapito' => $dati['recapito'] ?? null, 'note' => $dati['note'] ?? null], filled(...));
        if ($persona !== [] && blank($dati['informativa_il'] ?? null)) {
            throw ValidationException::withMessages(['informativa_il' => 'Per scrivere i dati della persona serve il giorno in cui ha ricevuto l\'informativa.']);
        }

        return $riga + ['dati' => $persona === [] ? null : $persona, 'informativa_il' => $dati['informativa_il'] ?? null];
    }

    private function soloCodice(): bool
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'))->impostazioni(BeneficiariSettings::class)->solo_codice;
    }

    /** Traccia di chi legge o cambia. Le letture una volta al giorno. */
    private function annota(string $chiave, ?Beneficiario $beneficiario, string $evento, string $testo, bool $unaAlGiorno = true): void
    {
        /** @var Utente|null $chi */
        $chi = auth()->user();
        if ($unaAlGiorno && ! cache()->add('beneficiari:'.session('associazione_id').":{$chiave}:letto:{$chi?->id}", true, OraItaliana::mezzanotte()->addDay())) {
            return;
        }
        $registro = activity('accessi')->causedBy($chi)->event($evento);
        if ($beneficiario !== null) {
            $registro->performedOn($beneficiario);
        }
        $registro->log($testo);
    }
}

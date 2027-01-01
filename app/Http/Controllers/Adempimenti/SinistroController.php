<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\PolizzaVolontari;
use App\Models\RegistrazioneProtocollo;
use App\Models\Sinistro;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Struttura\LogoAssociazione;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Registro degli infortuni: scheda del fatto, denuncia all'assicurazione, stampa annuale. */
class SinistroController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Sinistro::class);
        $anno = $this->anno($request);

        return view('adempimenti.infortuni', ['anno' => $anno, 'sinistri' => $this->dellAnno($anno)->withCount('media')->orderByDesc('accaduto_il')->get()]);
    }

    public function create(): View
    {
        $this->authorize('create', Sinistro::class);

        return view('adempimenti.infortunio', ['sinistro' => new Sinistro, 'polizze' => $this->polizze(), 'numeroSocio' => null]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Sinistro::class);
        $sinistro = Sinistro::query()->create($this->valida($request) + ['registrato_da' => (string) $request->user()?->nome_completo]);
        $this->annota($sinistro, 'creato', 'Infortunio registrato');

        return redirect()->route('infortuni.edit', $sinistro)->with('success', $sinistro->denuncia_entro === null
            ? 'Registrato. Leggi nella polizza entro quando va denunciato e scrivi il termine.'
            : 'Registrato. La denuncia va fatta entro il '.$sinistro->denuncia_entro->format('d/m/Y').'.');
    }

    public function edit(Request $request, Sinistro $sinistro): View
    {
        $this->authorize('view', $sinistro);
        // Dati sulla salute: resta traccia di chi li apre, una volta al giorno
        if (cache()->add("infortunio:{$sinistro->id}:letto:{$request->user()?->getAuthIdentifier()}", true, OraItaliana::mezzanotte()->addDay())) {
            $this->annota($sinistro, 'consultato', 'Scheda di un infortunio aperta');
        }

        return view('adempimenti.infortunio', [
            'sinistro' => $sinistro->load('protocollo'),
            'polizze' => $this->polizze($sinistro->polizza_id),
            'numeroSocio' => $this->numeroSocio($sinistro),
        ]);
    }

    public function update(Request $request, Sinistro $sinistro): RedirectResponse
    {
        $this->authorize('update', $sinistro);
        $sinistro->update($this->valida($request, $sinistro));
        $this->annota($sinistro, 'modificato', 'Scheda di un infortunio modificata');

        return redirect()->route('infortuni.edit', $sinistro)->with('success', 'Scheda salvata.'.($sinistro->denuncia_entro === null && $sinistro->denunciato_il === null && $sinistro->chiuso_il === null ? ' Manca il termine per la denuncia: leggilo nella polizza e scrivilo.' : ''));
    }

    public function destroy(Sinistro $sinistro): RedirectResponse
    {
        $this->authorize('delete', $sinistro);
        $this->annota($sinistro, 'eliminato', 'Infortunio eliminato');
        $sinistro->delete();

        return redirect()->route('infortuni.index', ['anno' => $sinistro->accaduto_il->year])->with('success', 'Scheda eliminata.');
    }

    /** Numero di protocollo per la denuncia: nel protocollo non va il nome della persona. */
    public function protocollo(Request $request, Sinistro $sinistro): RedirectResponse
    {
        $this->authorize('update', $sinistro);
        $this->authorize('create', RegistrazioneProtocollo::class);
        $dati = $request->validate(['mezzo' => ['required', Rule::in(array_keys(RegistrazioneProtocollo::MEZZI))]]);

        // Letta prima: dentro la transazione una lettura semplice fisserebbe i numeri di protocollo già visti
        $compagnia = $sinistro->polizza->compagnia ?? $sinistro->dati['copertura'] ?? 'Assicurazione';

        $registrazione = DB::transaction(function () use ($sinistro, $dati, $request, $compagnia): RegistrazioneProtocollo {
            $sinistro = Sinistro::query()->lockForUpdate()->findOrFail($sinistro->id);
            // Un numero annullato non conta: la denuncia ne può avere un altro
            if ($sinistro->protocollo_id !== null && RegistrazioneProtocollo::query()->whereKey($sinistro->protocollo_id)->whereNull('annullata_il')->lockForUpdate()->first() !== null) {
                throw ValidationException::withMessages(['mezzo' => 'La denuncia ha già un numero di protocollo.']);
            }
            $oggi = now('Europe/Rome')->toDateString();
            $registrazione = RegistrazioneProtocollo::registra($sinistro->associazione_id, [
                'verso' => 'uscita',
                'mezzo' => $dati['mezzo'],
                'data' => $oggi,
                'corrispondente' => mb_substr($compagnia, 0, 200),
                'oggetto' => 'Denuncia di sinistro del '.$sinistro->accaduto_il->format('d/m/Y'),
                'registrata_da' => $request->user()?->getAuthIdentifier(),
            ]);
            $sinistro->update(['protocollo_id' => $registrazione->id, 'denunciato_il' => $sinistro->denunciato_il ?? $oggi]);

            return $registrazione;
        });

        return redirect()->route('infortuni.edit', $sinistro)->with('success', 'Protocollo '.$registrazione->numero_completo.' assegnato alla denuncia.');
    }

    public function denunciaPdf(Sinistro $sinistro): Response
    {
        $this->authorize('view', $sinistro);
        $this->annota($sinistro, 'scaricato', 'Denuncia di un infortunio scaricata');

        return $this->pdf('adempimenti.pdf.infortunio', ['sinistro' => $sinistro->load(['polizza', 'protocollo'])], 'portrait', 'denuncia-'.$sinistro->accaduto_il->format('Y-m-d').'.pdf');
    }

    public function registroPdf(Request $request): Response
    {
        $this->authorize('viewAny', Sinistro::class);
        $anno = $this->anno($request);
        activity('accessi')->causedBy($request->user())->event('scaricato')->log("Registro degli infortuni {$anno} scaricato");

        return $this->pdf('adempimenti.pdf.infortuni', ['anno' => $anno, 'sinistri' => $this->dellAnno($anno)->orderBy('accaduto_il')->get()], 'landscape', "registro-infortuni-{$anno}.pdf");
    }

    /** @return array<string, mixed> */
    private function valida(Request $request, ?Sinistro $sinistro = null): array
    {
        $dati = $request->validate([
            'accaduto_il' => ['required', 'date_format:Y-m-d\TH:i', 'after:2000-01-01', 'before_or_equal:'.now('Europe/Rome')->format('Y-m-d\TH:i')],
            'numero_socio' => ['nullable', 'string', 'max:50'],
            'persona' => ['required_without:numero_socio', 'nullable', 'string', 'max:200'],
            'ruolo' => ['required', Rule::in(array_keys(Sinistro::RUOLI))],
            'nato_il' => ['nullable', 'date_format:Y-m-d', 'before:'.OraItaliana::oggi()->toDateString()],
            'recapito' => ['nullable', 'string', 'max:255'],
            'luogo' => ['required', 'string', 'max:255'],
            'attivita' => ['nullable', 'string', 'max:255'],
            'descrizione' => ['required', 'string', 'max:5000'],
            'lesioni' => ['nullable', 'string', 'max:2000'],
            'soccorsi' => ['nullable', 'string', 'max:2000'],
            'testimoni' => ['nullable', 'string', 'max:2000'],
            'polizza_id' => ['nullable', 'uuid'],
            'copertura' => ['nullable', 'string', 'max:200'],
            'denuncia_entro' => ['nullable', 'date_format:Y-m-d'],
            'denunciato_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'pratica' => ['nullable', 'string', 'max:100'],
            'chiuso_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'esito' => ['nullable', 'string', 'max:2000'],
        ], ['persona.required_without' => 'Scrivi il nome della persona o il suo numero socio.'], [
            'accaduto_il' => 'data del fatto', 'nato_il' => 'data di nascita', 'denuncia_entro' => 'termine per la denuncia', 'denunciato_il' => 'data della denuncia', 'chiuso_il' => 'data di chiusura', 'attivita' => 'attività',
        ]);
        $giorno = Carbon::parse($dati['accaduto_il']);
        foreach (['denuncia_entro', 'denunciato_il', 'chiuso_il'] as $campo) {
            if (isset($dati[$campo]) && $dati[$campo] < $giorno->toDateString()) {
                throw ValidationException::withMessages([$campo => 'Questa data non può venire prima del fatto.']);
            }
        }

        $numero = $dati['numero_socio'] ?? null;
        // Chi non vede i soci salva la scheda senza perdere il collegamento già fatto
        $collegato = $sinistro !== null && $numero === $this->numeroSocio($sinistro) ? $sinistro->socio_id : null;
        $socio = $numero !== null && Gate::allows('viewAny', Socio::class) ? Socio::query()->where('numero_socio', $numero)->first() : null;
        if ($numero !== null && $socio === null && $collegato === null) {
            throw ValidationException::withMessages(['numero_socio' => Gate::allows('viewAny', Socio::class)
                ? 'Nessun socio con questo numero.'
                : 'Per collegare un socio serve il permesso di vedere i soci. Puoi scrivere nome e dati a mano.']);
        }
        if ($socio !== null && $sinistro?->socio_id !== null && $socio->id !== $sinistro->socio_id && $collegato === null) {
            // Corretto il numero: quello che era rimasto del socio di prima non vale
            foreach (['persona', 'nato_il', 'recapito'] as $campo) {
                if (($dati[$campo] ?? null) === ($sinistro->dati[$campo] ?? null)) {
                    $dati[$campo] = null;
                }
            }
        }
        if ($socio !== null) {
            // Dall'anagrafica solo i campi lasciati vuoti
            $dati['persona'] ??= $socio->nome_completo;
            $dati['nato_il'] ??= $socio->data_nascita?->toDateString();
            $dati['recapito'] ??= $socio->telefono ?? $socio->email;
        }
        $dati['persona'] ??= $sinistro->dati['persona'] ?? null;
        $polizza = isset($dati['polizza_id']) ? PolizzaVolontari::query()->find($dati['polizza_id'])
            ?? throw ValidationException::withMessages(['polizza_id' => 'Scegli una polizza dall\'elenco.']) : null;

        // Se cambiano il giorno o la polizza, il termine calcolato prima non vale più. Quello scritto a mano resta
        $calcolato = $sinistro?->polizza?->giorni_denuncia === null ? null : $sinistro->accaduto_il->copy()->addDays($sinistro->polizza->giorni_denuncia)->toDateString();
        if ($sinistro !== null && $calcolato !== null && ($dati['denuncia_entro'] ?? null) === $calcolato
            && (! $sinistro->accaduto_il->isSameDay($giorno) || $sinistro->polizza_id !== $polizza?->id)) {
            $dati['denuncia_entro'] = null;
        }

        return [
            'socio_id' => $collegato ?? $socio?->id,
            'polizza_id' => $polizza?->id,
            'accaduto_il' => $giorno,
            'dati' => array_filter(Arr::only($dati, array_keys(Sinistro::CAMPI)), filled(...)),
            'denuncia_entro' => $dati['denuncia_entro'] ?? ($polizza?->giorni_denuncia === null ? null : $giorno->copy()->addDays($polizza->giorni_denuncia)->toDateString()),
            'denunciato_il' => $dati['denunciato_il'] ?? null,
            'chiuso_il' => $dati['chiuso_il'] ?? null,
        ];
    }

    /** Numero del socio collegato, anche se è nel cestino, se è fra quelli che chi guarda può vedere. */
    private function numeroSocio(Sinistro $sinistro): ?string
    {
        return $sinistro->socio_id === null ? null : Socio::query()->withTrashed()->whereKey($sinistro->socio_id)->first(['id', 'numero_socio'])?->numero_socio;
    }

    /** @return Builder<Sinistro> */
    private function dellAnno(int $anno): Builder
    {
        return Sinistro::query()->with('polizza')->whereBetween('accaduto_il', ["{$anno}-01-01 00:00:00", "{$anno}-12-31 23:59:59"]);
    }

    /** @return Collection<int, PolizzaVolontari> */
    private function polizze(?string $scelta = null): Collection
    {
        return PolizzaVolontari::query()->whereDate('al', '>=', OraItaliana::giorno()->subYears(2))->orWhere('id', $scelta)->orderByDesc('al')->get();
    }

    private function anno(Request $request): int
    {
        return min(max((int) $request->query('anno', (string) OraItaliana::oggi()->year), 2000), OraItaliana::oggi()->year);
    }

    private function annota(Sinistro $sinistro, string $evento, string $testo): void
    {
        /** @var Utente|null $chi */
        $chi = auth()->user();
        activity('accessi')->causedBy($chi)->performedOn($sinistro)->event($evento)->log($testo);
    }

    /** @param  array<string, mixed>  $dati */
    private function pdf(string $vista, array $dati, string $verso, string $nome): Response
    {
        $associazione = Associazione::query()->findOrFail((string) session('associazione_id'));

        return Pdf::loadView($vista, $dati + [
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->setPaper('a4', $verso)->download($nome);
    }
}

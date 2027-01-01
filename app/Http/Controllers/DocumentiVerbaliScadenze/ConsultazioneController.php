<?php

namespace App\Http\Controllers\DocumentiVerbaliScadenze;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\RichiestaConsultazione;
use App\Notifications\Struttura\ConsultazioneNotification;
use App\Settings\ConsultazioneSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Registro delle richieste di vedere i libri sociali, con termine e risposta. */
class ConsultazioneController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', RichiestaConsultazione::class);

        return view('documenti-verbali-scadenze.consultazioni.index', [
            // Prima quelle a cui rispondere, dalla più urgente
            'richieste' => RichiestaConsultazione::query()->with(['socio' => fn ($q) => $q->withTrashed()])
                ->orderByRaw('chiusa_il is not null')->orderByRaw('case when chiusa_il is null and entro_il is not null then entro_il else \'9999-12-31\' end')
                ->orderByDesc('created_at')->paginate(50),
            'libri' => RichiestaConsultazione::LIBRI,
            'esiti' => RichiestaConsultazione::ESITI,
            'impostazioni' => $this->associazione($request)->impostazioni(ConsultazioneSettings::class),
        ]);
    }

    public function show(RichiestaConsultazione $richiesta): View
    {
        $this->authorize('view', $richiesta);

        return view('documenti-verbali-scadenze.consultazioni.show', [
            'richiesta' => $richiesta->load(['socio' => fn ($q) => $q->withTrashed(), 'verbale', 'gestitaDa']),
            'libro' => RichiestaConsultazione::LIBRI[$richiesta->libro] ?? $richiesta->libro,
            'esiti' => $this->esitiAmmessi($richiesta),
            'nomiEsiti' => RichiestaConsultazione::ESITI,
            'verbali' => $richiesta->verbaliPossibili()->orderByDesc('data_riunione')->limit(300)->get(['id', 'titolo', 'numero', 'anno', 'data_riunione']),
            'giorniCopia' => $this->regole($richiesta)->giorni_copia,
        ]);
    }

    public function update(Request $request, RichiestaConsultazione $richiesta): RedirectResponse
    {
        $this->authorize('update', $richiesta);
        $dati = $request->validate([
            'letta_il' => ['required', 'integer'],
            'esito' => ['required', Rule::in(array_keys($this->esitiAmmessi($richiesta)))],
            'appuntamento_il' => ['required_if:esito,'.RichiestaConsultazione::ESITO_APPUNTAMENTO, 'nullable', 'date', 'after_or_equal:'.OraItaliana::oggi()->toDateString()],
            'verbale_id' => ['required_if:esito,'.RichiestaConsultazione::ESITO_COPIA, 'nullable', 'uuid'],
            'giorni' => ['required_if:esito,'.RichiestaConsultazione::ESITO_COPIA, 'nullable', 'integer', 'min:1', 'max:60'],
            'risposta' => ['required_if:esito,'.RichiestaConsultazione::ESITO_RESPINTA, 'nullable', 'string', 'max:3000'],
        ], ['risposta.required_if' => 'Scrivi il motivo del rifiuto.'], ['appuntamento_il' => 'data e ora', 'verbale_id' => 'verbale', 'giorni' => 'giorni di validità']);

        $copia = $dati['esito'] === RichiestaConsultazione::ESITO_COPIA;
        if ($copia && ! $richiesta->verbaliPossibili()->whereKey($dati['verbale_id'])->exists()) {
            throw ValidationException::withMessages(['verbale_id' => 'Scegli un verbale approvato tra quelli dell\'elenco.']);
        }

        DB::transaction(function () use ($request, $richiesta, $dati, $copia): void {
            $bloccata = RichiestaConsultazione::query()->lockForUpdate()->findOrFail($richiesta->id);
            if ($bloccata->updated_at?->getTimestamp() !== (int) $dati['letta_il']) {
                throw ValidationException::withMessages(['esito' => 'Un\'altra persona ha già risposto: rileggi la richiesta prima di cambiarla.']);
            }
            $bloccata->update([
                'esito' => $dati['esito'],
                'risposta' => $dati['risposta'] ?? null,
                'appuntamento_il' => $dati['esito'] === RichiestaConsultazione::ESITO_APPUNTAMENTO ? $dati['appuntamento_il'] : null,
                'verbale_id' => $copia ? $dati['verbale_id'] : null,
                'copia_scade_il' => $copia ? now()->addDays((int) $dati['giorni']) : null,
                'chiusa_il' => now(),
                'gestita_da' => $request->user()?->getKey(),
            ]);
        });
        $richiesta->refresh();

        $indirizzo = $this->indirizzo($richiesta);
        if ($indirizzo !== null) {
            Notification::route('mail', $indirizzo)->notify(new ConsultazioneNotification($richiesta));
        }

        return redirect()->route('consultazioni.index')->with('success', $indirizzo === null
            ? 'Risposta salvata. Manca un indirizzo email che funziona: avvisa tu chi l\'ha chiesta.'
            : 'Risposta salvata e inviata per email.');
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        $this->authorize('impostazioni', RichiestaConsultazione::class);
        $dati = $request->validate([
            'attiva' => ['boolean'],
            'giorni_risposta' => ['nullable', 'integer', 'min:1', 'max:365'],
            'copia_ammessa' => ['boolean'],
            'giorni_copia' => ['required', 'integer', 'min:1', 'max:60'],
            'istruzioni' => ['nullable', 'string', 'max:3000'],
        ], [], ['giorni_risposta' => 'giorni per rispondere', 'giorni_copia' => 'giorni di validità della copia']);
        $this->associazione($request)->impostazioni(ConsultazioneSettings::class)
            ->aggiorna(['attiva' => $request->boolean('attiva'), 'copia_ammessa' => $request->boolean('copia_ammessa')] + $dati + ['giorni_risposta' => null, 'istruzioni' => null]);

        return redirect()->route('consultazioni.index')->with('success', 'Impostazioni salvate.');
    }

    /** @return array<string, string> */
    private function esitiAmmessi(RichiestaConsultazione $richiesta): array
    {
        $copia = $richiesta->libro !== RichiestaConsultazione::LIBRO_SOCI && $this->regole($richiesta)->copia_ammessa;

        return array_filter(RichiestaConsultazione::ESITI, fn (string $esito): bool => $copia || $esito !== RichiestaConsultazione::ESITO_COPIA, ARRAY_FILTER_USE_KEY);
    }

    private function regole(RichiestaConsultazione $richiesta): ConsultazioneSettings
    {
        return Associazione::query()->findOrFail($richiesta->associazione_id)->impostazioni(ConsultazioneSettings::class);
    }

    /** Chi ha chiesto dal sito o come tutore riceve la risposta sul suo account. */
    private function indirizzo(RichiestaConsultazione $richiesta): ?string
    {
        if ($richiesta->account_id !== null) {
            return $richiesta->account?->isAttivo() ? $richiesta->account->email : null;
        }
        $socio = $richiesta->da_tutore ? null : $richiesta->socio;

        return $socio !== null && filled($socio->email) && ! $socio->emailNonFunziona() ? $socio->email : null;
    }

    private function associazione(Request $request): Associazione
    {
        return Associazione::query()->findOrFail(session('associazione_id') ?? $request->user()?->associazione_id);
    }
}

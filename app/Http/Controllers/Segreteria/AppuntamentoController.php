<?php

namespace App\Http\Controllers\Segreteria;

use App\Http\Controllers\Controller;
use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Models\FasciaAppuntamento;
use App\Models\RichiestaSegreteria;
use App\Models\Sede;
use App\Services\Calendario\CalendarioAperture;
use App\Services\Segreteria\AppuntamentiSegreteria;
use App\Settings\AppuntamentiSettings;
use App\Support\OraItaliana;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Agenda della segreteria e orari in cui riceve. Permessi: segreteria.*, come le richieste dei soci. */
class AppuntamentoController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request, CalendarioAperture $calendario): View
    {
        $this->authorize('viewAny', RichiestaSegreteria::class);
        $associazione = $this->associazione($request);
        $dal = OraItaliana::adesso()->startOfDay();
        $chiesto = $request->query('dal');
        if (is_string($chiesto) && CarbonImmutable::canBeCreatedFromFormat($chiesto, 'Y-m-d')) {
            $dal = CarbonImmutable::createFromFormat('!Y-m-d', $chiesto) ?: $dal;
        }
        $appuntamenti = Appuntamento::query()->with(['socio', 'sede' => fn ($q) => $q->withoutGlobalScopes()])->whereNull('disdetto_il')
            ->where('inizio', '>=', $dal->toDateTimeString())->orderBy('inizio')->paginate(50)->withQueryString();

        return view('segreteria.appuntamenti', [
            'appuntamenti' => $appuntamenti,
            // Una chiusura decisa dopo non sposta niente da sola: si avvisa chi tiene l'agenda
            'chiusi' => $appuntamenti->getCollection()->mapWithKeys(fn (Appuntamento $a): array => [$a->id => $calendario->motivoChiusura($a->inizio, $a->sede_id, $associazione->id)])->filter(),
            'adesso' => OraItaliana::adesso(),
            'dal' => $dal,
            'impostazioni' => $associazione->impostazioni(AppuntamentiSettings::class),
            'fasce' => FasciaAppuntamento::query()->with(['sede' => fn ($q) => $q->withoutGlobalScopes()])->orderBy('giorno')->orderBy('dalle')->get(),
            'sedi' => Sede::query()->where('associazione_id', $associazione->id)->orderBy('nome')->get(),
        ]);
    }

    public function annulla(Request $request, Appuntamento $appuntamento, AppuntamentiSegreteria $servizio): RedirectResponse
    {
        abort_unless($request->user()?->can('segreteria.update'), 403);
        $dati = $request->validate(['messaggio' => ['nullable', 'string', 'max:500']]);
        $avvisato = $servizio->annulla($appuntamento, $dati['messaggio'] ?? null);

        return redirect()->route('appuntamenti.index')->with('success', 'Appuntamento annullato'.($avvisato ? ': il socio riceve un\'email.' : '. Manca un indirizzo email che funziona: avvisa tu il socio.'));
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        $this->authorize('impostazioni', RichiestaSegreteria::class);
        $dati = $request->validate([
            'attivi' => ['boolean'],
            'preavviso' => ['required', 'integer', 'between:0,336'],
            'avanti' => ['required', 'integer', 'between:1,60'],
            'massimo' => ['required', 'integer', 'between:1,10'],
            'istruzioni' => ['nullable', 'string', 'max:500'],
        ]);
        $this->associazione($request)->impostazioni(AppuntamentiSettings::class)->aggiorna([...$dati, 'attivi' => $request->boolean('attivi'), 'istruzioni' => $dati['istruzioni'] ?? null]);

        return redirect()->route('appuntamenti.index')->with('success', 'Impostazioni salvate.');
    }

    public function salvaFascia(Request $request): RedirectResponse
    {
        $this->authorize('impostazioni', RichiestaSegreteria::class);
        $associazione = $this->associazione($request);
        $dati = $request->validate([
            'giorno' => ['required', Rule::in(array_keys(FasciaAppuntamento::GIORNI))],
            'dalle' => ['required', 'date_format:H:i'],
            'alle' => ['required', 'date_format:H:i', 'after:dalle'],
            'durata' => ['required', 'integer', 'between:5,240'],
            'sede_id' => ['nullable', 'uuid', Rule::exists('sedi', 'id')->where('associazione_id', $associazione->id)],
        ]);
        $sede = $dati['sede_id'] ?? null;
        if (CarbonImmutable::parse($dati['dalle'])->addMinutes((int) $dati['durata'])->gt(CarbonImmutable::parse($dati['alle']))) {
            throw ValidationException::withMessages(['durata' => 'Fra i due orari non ci sta nemmeno un appuntamento.']);
        }
        // Una fascia sola per volta in ogni sede: due insieme darebbero lo stesso posto a due persone
        if (FasciaAppuntamento::query()->where('sede_id', $sede)->where('giorno', $dati['giorno'])->where('dalle', '<', $dati['alle'])->where('alle', '>', $dati['dalle'])->exists()) {
            throw ValidationException::withMessages(['dalle' => 'In questo orario c\'è già un\'altra fascia.']);
        }
        FasciaAppuntamento::create(['associazione_id' => $associazione->id, 'sede_id' => $sede] + $dati);

        return redirect()->route('appuntamenti.index')->with('success', 'Orario aggiunto.');
    }

    /** Gli appuntamenti già presi restano. */
    public function togliFascia(FasciaAppuntamento $fascia): RedirectResponse
    {
        $this->authorize('impostazioni', RichiestaSegreteria::class);
        $fascia->delete();

        return redirect()->route('appuntamenti.index')->with('success', 'Orario tolto. Gli appuntamenti già presi restano.');
    }

    private function associazione(Request $request): Associazione
    {
        return Associazione::query()->findOrFail(session('associazione_id') ?? $request->user()?->associazione_id);
    }
}

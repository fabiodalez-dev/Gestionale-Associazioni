<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use App\Models\Socio;
use App\Services\Email\MancatiRecapiti;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Indirizzi email dei soci che non funzionano. */
class EmailRecapitiController extends Controller
{
    public function index(): View
    {
        Gate::authorize('viewAny', EmailLog::class);
        Gate::authorize('viewAny', Socio::class);

        return view('email.recapiti', [
            'soci' => Socio::query()->where('email_errori', '>', 0)->orderByDesc('email_errori')->orderBy('cognome')->orderBy('nome')->paginate(50),
        ]);
    }

    /** Messaggio di ritorno caricato o incollato, oppure solo l'indirizzo. */
    public function store(Request $request, MancatiRecapiti $recapiti): RedirectResponse
    {
        Gate::authorize('viewAny', EmailLog::class);
        $dati = $request->validate([
            'file' => ['nullable', 'file', 'max:2048', 'extensions:eml,txt'],
            'messaggio' => ['nullable', 'string', 'max:200000'],
            'indirizzo' => ['nullable', 'email', 'max:255'],
        ], [], ['messaggio' => 'messaggio di errore']);
        $testo = $request->hasFile('file') ? mb_scrub((string) $request->file('file')->get(), 'UTF-8') : (string) ($dati['messaggio'] ?? '');

        if (filled($dati['indirizzo'] ?? null)) {
            $esiti = [mb_strtolower($dati['indirizzo']) => $testo === '' ? ['motivo' => 'Segnato a mano', 'permanente' => true] : $recapiti->classifica($testo)];
        } else {
            $esiti = $recapiti->leggi($testo);
        }
        if ($esiti === []) {
            throw ValidationException::withMessages(['messaggio' => 'Nel messaggio non c\'è un destinatario riconoscibile. Scrivi tu l\'indirizzo.']);
        }
        if (array_filter($esiti) === []) {
            throw ValidationException::withMessages(['messaggio' => 'L\'errore non dipende dall\'indirizzo del destinatario: spesso è un filtro antispam. Per segnarlo lo stesso scrivi solo l\'indirizzo.']);
        }

        $segnati = [];
        foreach (Socio::query()->whereIn('email', array_keys(array_filter($esiti)))->get() as $socio) {
            $esito = $esiti[mb_strtolower((string) $socio->email)] ?? null;
            if ($esito !== null && Gate::allows('update', $socio)) {
                $recapiti->segna($socio, $esito['motivo'], $esito['permanente']);
                $segnati[] = $socio->nome_completo;
            }
        }
        if ($segnati === []) {
            throw ValidationException::withMessages(['indirizzo' => 'Nessun socio che puoi modificare ha questo indirizzo.']);
        }

        return redirect()->route('email-recapiti.index')->with('success', 'Segnato: '.implode(', ', $segnati).'.');
    }

    /** L'indirizzo funziona: si riparte da zero. */
    public function destroy(Socio $socio): RedirectResponse
    {
        Gate::authorize('update', $socio);
        $socio->azzeraErroriEmail();
        $socio->save();

        return back()->with('success', 'Le email a '.$socio->nome_completo.' ripartono.');
    }
}

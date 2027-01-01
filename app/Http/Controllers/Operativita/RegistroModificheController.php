<?php

namespace App\Http\Controllers\Operativita;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\RegistroAttivita\Annota;
use App\Services\RegistroAttivita\PulisceRegistro;
use App\Services\RegistroAttivita\RegistroAttivita;
use App\Settings\RegistroSettings;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Registro modifiche (f.6 del piano "Gestione 2"): che cosa hanno fatto gli
 * operatori, dal log spatie/activitylog dei modelli. La pagina chiede
 * struttura.view; ogni riga chiede in più il permesso del suo modulo
 * (RegistroAttivita, TipiAttivita).
 */
class RegistroModificheController extends Controller
{
    private const BLOCCO = 500;

    public function index(Request $request): View
    {
        $registro = $this->registro($request);
        $filtri = $registro->filtri($request->query());
        $attivita = $registro->query($filtri)->orderByDesc('created_at')->orderByDesc('id')->paginate(25)->withQueryString();

        return view('operativita.registro-modifiche.index', [
            'attivita' => $attivita,
            'righe' => $registro->presenta($attivita->getCollection()),
            'aree' => array_map(array_keys(...), $registro->aree),
            'azioni' => array_intersect_key(RegistroAttivita::ETICHETTE_AZIONI, array_flip(RegistroAttivita::AZIONI)),
            'utentiTenant' => Utente::query()->where('associazione_id', Socio::currentAssociazioneId())
                ->orderBy('nome')->orderBy('cognome')->get(['id', 'nome', 'cognome', 'email']),
            'filtri' => $filtri,
            'associazione' => Associazione::query()->findOrFail(Socio::currentAssociazioneId()),
        ]);
    }

    /**
     * Per quanto tempo l'associazione conserva le attività. Se la durata nuova
     * ne farebbe cancellare qualcuna, prima si dice quante e si chiede conferma.
     */
    public function conservazione(Request $request, PulisceRegistro $pulizia): RedirectResponse
    {
        $associazione = Associazione::query()->findOrFail(Socio::currentAssociazioneId());
        Gate::authorize('manageSettings', $associazione);
        $giorni = (int) $request->validate([
            'giorni' => ['required', 'integer', 'between:'.RegistroSettings::MINIMO.','.RegistroSettings::MASSIMO],
        ], attributes: ['giorni' => 'numero di giorni'])['giorni'];

        $impostazioni = $associazione->impostazioni(RegistroSettings::class);
        $prima = $impostazioni->giorni;
        if ($giorni === $prima) {
            return redirect()->route('registro-modifiche.index')->with('success', 'Durata invariata.');
        }
        $perse = $giorni < $prima ? $pulizia->quante($associazione->id, $giorni) : 0;
        if ($perse > 0 && $request->input('conferma') !== (string) $giorni) {
            return redirect()->route('registro-modifiche.index')->with('riduzione_registro', ['giorni' => $giorni, 'attivita' => $perse]);
        }

        $impostazioni->aggiorna(['giorni' => $giorni]);
        activity()->causedBy($request->user())->performedOn($associazione)->event('updated')
            ->withChanges(['old' => ['giorni_registro' => $prima], 'attributes' => ['giorni_registro' => $giorni]])
            ->log('Cambiata la durata del registro modifiche');

        return redirect()->route('registro-modifiche.index')->with('success', "Le attività si conservano per {$giorni} giorni.");
    }

    /** Le stesse righe della pagina, con gli stessi filtri e permessi. */
    public function export(Request $request): StreamedResponse
    {
        $registro = $this->registro($request);
        // Permessi e sedi si fissano qui, non quando parte lo stream
        $filtri = $registro->filtri($request->query());
        $query = $registro->query($filtri);
        // Nel file non entra la riga di questa esportazione
        $query->where('id', '<=', (int) (clone $query)->max('id'));
        Annota::esportazione(Associazione::class, 'Registro modifiche', $query, ['area' => $filtri['modello'] === '' ? $filtri['area'] : '', 'tipo' => $filtri['modello'],
            'azione' => $filtri['azione'], 'operatore' => $filtri['utente_id'], 'dal' => $filtri['dal'], 'al' => $filtri['al']]);

        return response()->streamDownload(function () use ($registro, $query): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel apre correttamente gli accenti
            fputcsv($out, ['Data', 'Operatore', 'Azione', 'Area', 'Tipo', 'Elemento', 'Dettaglio'], ';', escape: '');
            $query->chunkByIdDesc(self::BLOCCO, function ($attivita) use ($registro, $out): void {
                foreach ($registro->presenta($attivita) as $r) {
                    $campi = array_map(fn (array $c): string => $c['campo'].': '.implode(' → ', array_filter([$c['prima'], $c['dopo']], filled(...))), $r['campi']);
                    fputcsv($out, CellaSicura::riga([
                        $r['data'], $r['operatore'], $r['azione'], $r['area'], $r['tipo'], $r['nome'],
                        implode('; ', array_filter([$r['testo'], ...$campi], filled(...))),
                    ]), ';', escape: '');
                }
            });
            fclose($out);
        }, 'registro-modifiche-'.OraItaliana::adesso()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function registro(Request $request): RegistroAttivita
    {
        /** @var Utente $utente */
        $utente = $request->user();
        abort_unless($this->autorizzato($utente), 403);

        return new RegistroAttivita($utente, (string) Socio::currentAssociazioneId());
    }

    /**
     * Permesso struttura.view con fallback su ruolo (stessa logica delle
     * Policy quando i permessi spatie non sono seedati).
     */
    private function autorizzato(Utente $utente): bool
    {
        if ($utente->isSuperAdmin()) {
            return true;
        }

        try {
            return $utente->hasPermissionTo('struttura.view');
        } catch (\Throwable) {
            return $utente->isAdminAssociazione();
        }
    }
}

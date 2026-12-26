<?php

namespace App\Http\Controllers\Operativita;

use App\Http\Controllers\Controller;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\RegistroAttivita\RegistroAttivita;
use App\Support\CellaSicura;
use Illuminate\Http\Request;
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
        ]);
    }

    /** Le stesse righe della pagina, con gli stessi filtri e permessi. */
    public function export(Request $request): StreamedResponse
    {
        $registro = $this->registro($request);
        // Permessi e sedi si fissano qui, non quando parte lo stream
        $query = $registro->query($registro->filtri($request->query()));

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
        }, 'registro-modifiche-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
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

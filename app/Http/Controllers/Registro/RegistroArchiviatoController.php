<?php

namespace App\Http\Controllers\Registro;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\RegistroArchiviato;
use App\Models\Utente;
use App\Services\Registro\RegistriArchiviati;
use App\Services\RegistroAttivita\Annota;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Copie archiviate di protocollo, libro soci e registro dei volontari (#384). */
class RegistroArchiviatoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly RegistriArchiviati $archivio) {}

    public function store(Request $request, string $libro): RedirectResponse
    {
        $this->authorize('archivia', [RegistroArchiviato::class, $libro]);
        $anno = $libro === RegistroArchiviato::PROTOCOLLO
            // L'anno in corso cambia ancora
            ? (int) $request->validate(['anno' => ['required', 'integer', 'min:2000', 'max:'.(OraItaliana::oggi()->year - 1)]], ['anno.max' => 'Si archivia solo un anno finito.'])['anno']
            : null;
        /** @var Utente $utente */
        $utente = $request->user();
        $associazione = Associazione::query()->findOrFail((string) session('associazione_id'));
        // Un libro lungo sono molti PDF
        @set_time_limit(0);
        $parti = $this->archivio->archivia($associazione, $libro, $anno, $utente);

        return $this->pagina($libro, $anno)->with('success', $parti->count() === 1 ? 'Copia archiviata.' : 'Copia archiviata in '.$parti->count().' file.');
    }

    public function show(RegistroArchiviato $registro): BinaryFileResponse|RedirectResponse
    {
        $this->authorize('view', $registro);
        $percorso = $this->archivio->percorso($registro);
        if ($percorso === null) {
            return $this->pagina($registro->tipo, $registro->anno)->with('error', 'Il file manca o non è più quello archiviato: recuperalo da un backup.');
        }
        Annota::esportazione($registro, $registro->titolo.' (copia archiviata)', $registro->righe);

        return response()->download($percorso, $registro->nomeFile(), ['Content-Type' => 'application/pdf']);
    }

    public function destroy(RegistroArchiviato $registro): RedirectResponse
    {
        $this->authorize('delete', $registro);
        $this->archivio->elimina($registro);

        return $this->pagina($registro->tipo, $registro->anno)->with('success', 'Copia eliminata: il suo codice risulta annullato.');
    }

    private function pagina(string $tipo, ?int $anno): RedirectResponse
    {
        return match ($tipo) {
            RegistroArchiviato::PROTOCOLLO => redirect()->route('protocollo.index', ['anno' => $anno]),
            RegistroArchiviato::LIBRO_SOCI => redirect()->route('libro-soci.index'),
            default => redirect()->route('registro-volontari.index'),
        };
    }
}

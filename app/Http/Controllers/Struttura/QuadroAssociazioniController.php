<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\TagAssociazione;
use App\Services\Struttura\QuadroAssociazioni;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Quadro di tutte le associazioni, a schermo e in CSV. Solo super admin. */
class QuadroAssociazioniController extends Controller
{
    public function __construct(private readonly QuadroAssociazioni $quadro) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Associazione::class);
        $tag = $this->tag($request);
        $righe = $this->quadro->righe($tag);

        return view('struttura.associazioni.quadro', [
            'righe' => $righe,
            'totali' => collect(array_keys(QuadroAssociazioni::VOCI))->mapWithKeys(fn (string $voce): array => [$voce => $righe->sum(fn (array $r): int => $r['numeri'][$voce])]),
            'tag' => TagAssociazione::query()->orderBy('nome')->get(),
            'scelto' => $tag,
        ]);
    }

    public function csv(Request $request): StreamedResponse
    {
        Gate::authorize('viewAny', Associazione::class);
        $righe = $this->quadro->righe($this->tag($request));

        return response()->streamDownload(function () use ($righe): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Associazione', ...array_column(QuadroAssociazioni::VOCI, 0)], ';');
            foreach ($righe as $riga) {
                fputcsv($out, CellaSicura::riga([$riga['associazione']->nome, ...array_values($riga['numeri'])]), ';');
            }
            fclose($out);
        }, 'quadro-associazioni-'.OraItaliana::oggi()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function tag(Request $request): ?TagAssociazione
    {
        $scelto = $request->query('tag');

        return is_string($scelto) && $scelto !== '' ? TagAssociazione::query()->findOrFail($scelto) : null;
    }
}

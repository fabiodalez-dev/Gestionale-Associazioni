<?php

namespace App\Http\Controllers\DocumentiVerbaliScadenze;

use App\Http\Controllers\Controller;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Sistema\CronDiRiserva;
use App\Services\Verbali\LibroVerbali;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Libro dei verbali di un organo per un anno, in un PDF solo. */
class LibroVerbaliController extends Controller
{
    public function __construct(private readonly LibroVerbali $libro) {}

    public function store(Request $request, CronDiRiserva $cron): RedirectResponse
    {
        Gate::authorize('viewAny', Verbale::class);
        $organo = $request->string('organo')->limit(50, '')->toString();
        $anno = $request->integer('anno');
        $associazioneId = Verbale::currentAssociazioneId();
        $torna = redirect()->route('verbali.index');
        if ($associazioneId === null || ! $this->libro->verbali($associazioneId, $organo, $anno)->exists()) {
            return $torna->with('error', 'Nessun verbale per l\'organo e l\'anno scelti.');
        }
        // La coda della stampa la elabora solo il cron vero: senza, il libro non arriverebbe mai
        if ($cron->necessario()) {
            return $torna->with('error', 'Per preparare il libro serve il cron, che non risulta attivo. Chiedi all\'amministratore di configurarlo.');
        }
        /** @var Utente $utente */
        $utente = $request->user();
        // Doppio clic: basta una preparazione
        if (Cache::add('libro-verbali:'.sha1("{$utente->id}|{$associazioneId}|{$organo}|{$anno}"), true, 60)) {
            $this->libro->avvia($utente, $associazioneId, $organo, $anno);
        }

        return $torna->with('success', 'Il libro dei verbali è in preparazione. Quando è pronto ricevi una notifica, anche via email, con il link per scaricarlo, valido '.PdfABlocchi::ORE_CONSERVAZIONE_TMP.' ore.');
    }

    /** Link firmato, e solo per chi l'ha chiesto, nella sua associazione. */
    public function scarica(Request $request, string $lotto): BinaryFileResponse
    {
        Gate::authorize('viewAny', Verbale::class);
        $manifesto = $this->libro->manifesto($lotto);
        abort_unless($manifesto !== null && $manifesto['utente_id'] === $request->user()?->getAuthIdentifier() && $manifesto['associazione_id'] === Verbale::currentAssociazioneId(), 404);

        return response()->download($this->libro->file($lotto) ?? abort(404), 'libro-verbali-'.str($manifesto['organo'])->slug().'-'.$manifesto['anno'].'.pdf', ['Content-Type' => 'application/pdf']);
    }
}

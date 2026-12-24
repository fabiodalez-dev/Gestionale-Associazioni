<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\AttivitaAdmin;
use App\Models\RegolaConservazione;
use App\Models\Utente;
use App\Services\Privacy\Conservazione;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Tempi di conservazione dei dati e riduzione di quelli scaduti, dopo conferma. */
class ConservazioneController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly Conservazione $conservazione) {}

    public function index(): View
    {
        $this->authorize('viewAny', RegolaConservazione::class);
        $id = $this->associazioneId();
        $anteprima = Gate::allows('applica', RegolaConservazione::class) ? $this->conservazione->anteprima($id) : [];

        return view('adempimenti.conservazione', [
            'regole' => $this->conservazione->regole($id),
            'anteprima' => $anteprima,
            'impronta' => $this->conservazione->impronta($anteprima),
            'senzaData' => $this->conservazione->cessatiSenzaData($id),
        ]);
    }

    public function regole(Request $request): RedirectResponse
    {
        $this->authorize('create', RegolaConservazione::class);
        $regole = [];
        $nomi = [];
        foreach (RegolaConservazione::CATEGORIE as $categoria => $voce) {
            $regole['mesi.'.$categoria] = ['nullable', 'integer', 'min:'.RegolaConservazione::MESI_MINIMI, 'max:'.RegolaConservazione::MESI_MASSIMI];
            $nomi['mesi.'.$categoria] = 'mesi per «'.$voce['nome'].'»';
        }
        $dati = $request->validate($regole, [], $nomi);

        DB::transaction(function () use ($dati): void {
            foreach (array_keys(RegolaConservazione::CATEGORIE) as $categoria) {
                $mesi = $dati['mesi'][$categoria] ?? null;
                $mesi === null
                    ? RegolaConservazione::query()->where('categoria', $categoria)->get()->each->delete()
                    : RegolaConservazione::query()->updateOrCreate(['categoria' => $categoria], ['mesi' => (int) $mesi]);
            }
        });

        return redirect()->route('privacy-registri.conservazione')->with('success', 'Tempi salvati. Nulla è stato cancellato.');
    }

    public function applica(Request $request): RedirectResponse
    {
        $this->authorize('applica', RegolaConservazione::class);
        $request->validate(['impronta' => ['required', 'string'], 'conferma' => ['accepted']], ['conferma.accepted' => 'Conferma di aver controllato l\'elenco e fatto un backup.']);
        $id = $this->associazioneId();
        $anteprima = $this->conservazione->anteprima($id);
        if (! hash_equals($this->conservazione->impronta($anteprima), (string) $request->input('impronta'))) {
            throw ValidationException::withMessages(['impronta' => 'L\'elenco è cambiato da quando l\'hai aperto: ricontrollalo.']);
        }

        $fatte = array_filter($this->conservazione->applica($id, $anteprima));
        /** @var Utente $utente */
        $utente = $request->user();
        // Traccia di quanti e di chi l'ha deciso, senza nomi
        activity()->causedBy($utente)->event('conservazione')->withProperties(['associazione_id' => $id] + $fatte)->log('Dati ridotti per fine del periodo di conservazione');
        if (array_sum(array_column($this->conservazione->anteprima($id), 'totale')) === 0) {
            AttivitaAdmin::query()->aperte()->where('titolo', 'Dati oltre il tempo di conservazione')->get()
                ->each(fn (AttivitaAdmin $a) => $a->update(['stato' => AttivitaAdmin::STATO_COMPLETATA, 'completata_at' => now()]));
        }
        $testo = implode(', ', array_map(fn (string $c, int $n): string => mb_strtolower(RegolaConservazione::CATEGORIE[$c]['nome']).': '.$n, array_keys($fatte), $fatte));

        return redirect()->route('privacy-registri.conservazione')->with('success', $testo === '' ? 'Nessun dato da ridurre.' : 'Dati ridotti ('.$testo.').');
    }

    private function associazioneId(): string
    {
        $id = (string) session('associazione_id');
        abort_if($id === '', 404);

        return $id;
    }
}

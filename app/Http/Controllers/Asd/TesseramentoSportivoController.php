<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\TesseramentoSportivoRequest;
use App\Models\AffiliazioneSportiva;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Services\RegistroAttivita\Annota;
use App\Services\Soci\EsportaConModello;
use App\Services\Tessere\AnnoSociale;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tesseramenti sportivi (modalità ASD/SSD, issue #83): elenco per stagione
 * con ricerca ed export CSV, inserimento e modifica dalla scheda del socio
 * (tab Sport). Permessi delle tessere (TesseramentoSportivoPolicy), stesso
 * perimetro di sede dei soci.
 */
class TesseramentoSportivoController extends Controller
{
    use AuthorizesRequests;

    private const PER_PAGINA = 50;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', TesseramentoSportivo::class);

        [$stagione, $cerca, $affiliazioneId] = $this->filtri($request);
        $annoSociale = AnnoSociale::delTenant();

        $tesseramenti = $this->query($stagione, $cerca, $affiliazioneId)
            ->with(['socio:id,nome,cognome,numero_socio,qualifica', 'affiliazione:id,nome,sigla'])
            ->paginate(self::PER_PAGINA)
            ->withQueryString();

        $stagioni = TesseramentoSportivo::query()->distinct()->pluck('stagione')
            ->map(fn ($s) => (int) $s)
            ->push($annoSociale->corrente(), $stagione)
            ->unique()
            ->sortDesc()
            ->values();

        return view('asd.tesseramenti.index', [
            'tesseramenti' => $tesseramenti,
            'stagione' => $stagione,
            'stagioni' => $stagioni,
            'cerca' => $cerca,
            'affiliazioneId' => $affiliazioneId,
            'affiliazioni' => AffiliazioneSportiva::query()->orderBy('nome')->get(),
            'annoSociale' => $annoSociale,
            'totaleAgonisti' => $this->query($stagione, $cerca, $affiliazioneId)->where('agonista', true)->count(),
        ]);
    }

    public function export(Request $request, EsportaConModello $esporta): Response
    {
        $this->authorize('viewAny', TesseramentoSportivo::class);

        [$stagione, $cerca, $affiliazioneId] = $this->filtri($request);
        $annoSociale = AnnoSociale::delTenant();
        $query = $this->query($stagione, $cerca, $affiliazioneId)->with('socio');

        $filtri = ['ricerca' => $cerca, 'affiliazione' => $affiliazioneId];

        if (($modello = $esporta->scelto($request)) !== null) {
            $this->authorize('viewAny', Socio::class);

            // Una riga per tesseramento: il socio con due enti ha due righe
            return $esporta->scarica(
                $modello,
                $query->with('socio.ultimaTessera'),
                fn (TesseramentoSportivo $t): ?Socio => $t->socio?->setRelation('tesseramentiSportivi', new Collection([$t])),
                'socio.',
                $filtri,
            );
        }

        Annota::esportazione(TesseramentoSportivo::class, "Tesseramenti sportivi {$stagione}", $query, $filtri);

        return response()->streamDownload(function () use ($query, $annoSociale): void {
            $out = fopen('php://output', 'w');
            // BOM UTF-8 per Excel. Escape vuoto: le virgolette si raddoppiano
            // sempre (RFC 4180), anche dopo un backslash nel valore
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga(['Cognome', 'Nome', 'Numero socio', 'Codice fiscale', 'Data di nascita', 'Stagione', 'Ente', 'Numero tessera', 'Disciplina', 'Qualifica', 'Agonista', 'Inizio', 'Scadenza']), ';', escape: '');

            // A blocchi con i soci caricati per blocco (cursor() non fa
            // l'eager loading: una query per riga)
            foreach ($query->lazy(500) as $tesseramento) {
                $socio = $tesseramento->socio;
                fputcsv($out, CellaSicura::riga([
                    $socio?->cognome,
                    $socio?->nome,
                    $socio?->numero_socio,
                    $socio?->codice_fiscale,
                    $socio?->data_nascita?->format('d/m/Y'),
                    $annoSociale->etichetta((int) $tesseramento->stagione),
                    $tesseramento->ente_nome,
                    $tesseramento->numero_tessera,
                    $tesseramento->disciplina,
                    $tesseramento->etichettaQualifica(),
                    $tesseramento->agonista ? 'Sì' : 'No',
                    $tesseramento->data_inizio?->format('d/m/Y'),
                    $tesseramento->data_scadenza?->format('d/m/Y'),
                ]), ';', escape: '');
            }

            fclose($out);
        }, 'tesseramenti-sportivi-'.$stagione.'-'.OraItaliana::oggi()->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function store(TesseramentoSportivoRequest $request, Socio $socio): RedirectResponse
    {
        $this->authorize('view', $socio);
        $this->authorize('create', TesseramentoSportivo::class);

        TesseramentoSportivo::query()->create($request->dati() + [
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
        ]);

        return $this->allaScheda($socio, 'Tesseramento sportivo aggiunto.');
    }

    public function update(TesseramentoSportivoRequest $request, Socio $socio, TesseramentoSportivo $tesseramento): RedirectResponse
    {
        abort_unless($tesseramento->socio_id === $socio->id, 404);
        $this->authorize('update', $tesseramento);

        $tesseramento->update($request->dati());

        return $this->allaScheda($socio, 'Tesseramento sportivo aggiornato.');
    }

    public function destroy(Socio $socio, TesseramentoSportivo $tesseramento): RedirectResponse
    {
        abort_unless($tesseramento->socio_id === $socio->id, 404);
        $this->authorize('delete', $tesseramento);

        $tesseramento->delete();

        return $this->allaScheda($socio, 'Tesseramento sportivo eliminato.');
    }

    /**
     * @return array{0: int, 1: string, 2: string|null}
     */
    private function filtri(Request $request): array
    {
        $stagione = $request->query('stagione');
        $affiliazione = (string) $request->query('affiliazione', '');

        return [
            is_numeric($stagione) && (int) $stagione >= 2000 && (int) $stagione <= 2100
                ? (int) $stagione
                : AnnoSociale::delTenant()->corrente(),
            trim((string) $request->query('cerca', '')),
            $affiliazione !== '' ? $affiliazione : null,
        ];
    }

    /**
     * @return Builder<TesseramentoSportivo>
     */
    private function query(int $stagione, string $cerca, ?string $affiliazioneId): Builder
    {
        return TesseramentoSportivo::query()
            ->join('soci', 'soci.id', '=', 'tesseramenti_sportivi.socio_id')
            ->whereNull('soci.deleted_at')
            ->where('tesseramenti_sportivi.stagione', $stagione)
            ->when($affiliazioneId !== null, fn (Builder $q) => $q->where('tesseramenti_sportivi.affiliazione_id', $affiliazioneId))
            ->when($cerca !== '', function (Builder $q) use ($cerca): void {
                foreach (preg_split('/\s+/', $cerca) ?: [] as $parola) {
                    $like = '%'.addcslashes($parola, '%_\\').'%';
                    $q->where(fn (Builder $w) => $w->where('soci.cognome', 'like', $like)
                        ->orWhere('soci.nome', 'like', $like)
                        ->orWhere('soci.numero_socio', 'like', $like)
                        ->orWhere('tesseramenti_sportivi.numero_tessera', 'like', $like)
                        ->orWhere('tesseramenti_sportivi.disciplina', 'like', $like));
                }
            })
            ->select('tesseramenti_sportivi.*')
            ->orderBy('soci.cognome')
            ->orderBy('soci.nome')
            // Ordine stabile: l'export legge a blocchi
            ->orderBy('tesseramenti_sportivi.id');
    }

    private function allaScheda(Socio $socio, string $messaggio): RedirectResponse
    {
        return redirect()->route('soci.show', ['socio' => $socio, 'tab' => 'sport'])->with('success', $messaggio);
    }
}

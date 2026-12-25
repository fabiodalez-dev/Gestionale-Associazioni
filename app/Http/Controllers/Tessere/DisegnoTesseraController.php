<?php

namespace App\Http\Controllers\Tessere;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tessere\DisegnoTesseraRequest;
use App\Models\Associazione;
use App\Models\TesseraTemplate;
use App\Models\TipoSocio;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Tessere\Disegno\AnteprimaTessera;
use App\Services\Tessere\Disegno\DisegnoTessera;
use App\Services\Tessere\Disegno\DisposizioniTessera;
use App\Services\Tessere\Disegno\ImpaginaTessera;
use App\Services\Tessere\Disegno\SfondoTessera;
use App\Services\Tessere\FormatoStampaTessera;
use App\Services\Tessere\TesseraPdfRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Editor della tessera formato carta (issue #209). Il disegno sta sul modello:
 * una bozza su cui si lavora e la copia in uso, che è quella stampata.
 */
class DisegnoTesseraController extends Controller
{
    private const FONT = ['normale' => 'DejaVuSans.ttf', 'grassetto' => 'DejaVuSans-Bold.ttf'];

    public function __construct(
        private readonly AnteprimaTessera $anteprima,
        private readonly SfondoTessera $sfondo,
    ) {}

    /** Apre l'editor per il modello generico o di un tipo; se non c'è lo crea, senza testo. */
    public function nuovo(Request $request): RedirectResponse
    {
        Gate::authorize('create', TesseraTemplate::class);
        $request->validate(['tipo_socio_id' => ['nullable', 'uuid']]);

        $tipo = $request->filled('tipo_socio_id') ? TipoSocio::query()->findOrFail($request->input('tipo_socio_id')) : null;
        $associazioneId = (string) TesseraTemplate::currentAssociazioneId();

        $template = DB::transaction(function () use ($associazioneId, $tipo): TesseraTemplate {
            // Due clic insieme non fanno due modelli
            Associazione::query()->whereKey($associazioneId)->lockForUpdate()->firstOrFail();

            // Eliminando un tipo di socio il suo modello diventa generico: tra
            // più generici si apre quello che si stampa
            $modelli = TesseraTemplate::query()->where('associazione_id', $associazioneId)->where('tipo_socio_id', $tipo?->id)
                ->orderBy('created_at')->orderBy('id')->get();

            return $modelli->first(fn (TesseraTemplate $modello): bool => $modello->attivo && $modello->disegno !== null)
                ?? $modelli->first()
                ?? TesseraTemplate::create([
                    'associazione_id' => $associazioneId,
                    'tipo_socio_id' => $tipo?->id,
                    'titolo' => $tipo === null ? 'Tessera' : 'Tessera '.$tipo->nome,
                    'contenuto' => '',
                    'attivo' => true,
                ]);
        });

        return redirect()->route('tessere.disegno.modifica', $template);
    }

    public function modifica(TesseraTemplate $template, LogoAssociazione $logo, TesseraPdfRenderer $renderer): View
    {
        Gate::authorize('update', $template);

        /** @var Associazione $associazione */
        $associazione = $template->associazione()->firstOrFail();
        $disposizioni = DisposizioniTessera::tutte();
        $sfondi = [];
        foreach ($this->sfondo->file($template) as $nome => $percorso) {
            $sfondi[$nome] = $this->datiSfondo($template, $nome, $percorso);
        }

        return view('tessere.disegno', [
            'template' => $template->load('tipoSocio'),
            'disposizioni' => $disposizioni,
            'campi' => DisegnoTessera::CAMPI,
            'esempi' => $this->anteprima->esempi($associazione),
            'dati' => [
                'disegno' => DisegnoTessera::leggi($template->disegno_bozza) ?? DisegnoTessera::leggi($template->disegno) ?? ['fronte' => $disposizioni['classica']['fronte'], 'retro' => null],
                'versione' => $template->disegno_versione,
                'larghezza' => DisegnoTessera::LARGHEZZA,
                'altezza' => DisegnoTessera::ALTEZZA,
                'limiti' => DisegnoTessera::LIMITI,
                'qrMinimo' => DisegnoTessera::QR_MINIMO,
                'maxElementi' => DisegnoTessera::MAX_ELEMENTI,
                'puntiMinimi' => ImpaginaTessera::PUNTI_MINIMI,
                'interlinea' => ImpaginaTessera::INTERLINEA,
                'campi' => DisegnoTessera::CAMPI,
                'disposizioni' => array_map(fn (array $d): array => $d['fronte'], $disposizioni),
                'esempi' => $this->anteprima->esempi($associazione),
                'sfondi' => (object) $sfondi,
                'qr' => $this->anteprima->qr(),
                'logo' => $renderer->logoPercorso($associazione) === null ? null : $logo->url($associazione),
                'salva' => route('tessere.disegno.salva', $template),
                'carica' => route('tessere.disegno.immagine', $template),
            ],
        ]);
    }

    /** Salva la bozza e, con «attiva», la mette in uso. */
    public function salva(DisegnoTesseraRequest $request, TesseraTemplate $template): JsonResponse
    {
        $disegno = $request->disegno();
        $attiva = $request->boolean('attiva');

        return DB::transaction(function () use ($request, $template, $disegno, $attiva): JsonResponse {
            $attuale = TesseraTemplate::query()->whereKey($template->id)->lockForUpdate()->firstOrFail();

            if ($attuale->disegno_versione !== $request->integer('versione')) {
                return response()->json([
                    'message' => 'Il disegno è stato salvato da un\'altra persona, o in un\'altra finestra, dopo che l\'hai aperto.',
                    'versione' => $attuale->disegno_versione,
                ], 409);
            }
            if ($attiva && ! $attuale->attivo) {
                return response()->json(['message' => 'Questo modello non è attivo: attivalo dalla pagina dei template, poi usa il disegno.'], 422);
            }

            $attuale->update([
                'disegno_bozza' => $disegno,
                'disegno_versione' => $attuale->disegno_versione + 1,
            ] + ($attiva ? ['disegno' => $disegno] : []));
            DB::afterCommit(fn () => $this->sfondo->togliInutilizzate($attuale));

            return response()->json([
                'message' => $attiva ? 'Disegno in uso: da ora le tessere si stampano così.' : 'Bozza salvata. Le tessere si stampano ancora come prima.',
                'versione' => $attuale->disegno_versione,
            ]);
        });
    }

    /** Torna alla tessera classica. La bozza resta, per riprenderla. */
    public function classica(TesseraTemplate $template): RedirectResponse
    {
        Gate::authorize('update', $template);

        DB::transaction(fn () => TesseraTemplate::query()->whereKey($template->id)->lockForUpdate()->firstOrFail()->togliDisegno());

        return redirect()->route('tessere.templates.index')
            ->with('success', $template->tipo_socio_id === null
                ? 'Tessera classica ripristinata. Il disegno resta come bozza.'
                : 'Il disegno di questo tipo di socio non è più in uso e resta come bozza. Vale quello generico, se c\'è, altrimenti la tessera classica.');
    }

    public function caricaImmagine(Request $request, TesseraTemplate $template): JsonResponse
    {
        Gate::authorize('update', $template);
        $request->validate([
            'immagine' => ['required', 'file', 'mimes:jpg,jpeg,png', 'max:8192', 'dimensions:min_width=300,min_height=180,max_width=8000,max_height=8000'],
        ], [
            'immagine.mimes' => 'Lo sfondo deve essere un\'immagine JPG o PNG.',
            'immagine.max' => 'L\'immagine supera gli 8 MB.',
            'immagine.uploaded' => 'L\'immagine è troppo pesante per questo server.',
            'immagine.dimensions' => 'L\'immagine deve essere di almeno 300 × 180 pixel e al massimo 8000 × 8000.',
        ]);

        $media = $this->sfondo->salva($template, $request->file('immagine'));

        return response()->json(['nome' => $media->file_name] + $this->datiSfondo($template, $media->file_name, $media->getPath()), 201);
    }

    /** Sfondo per l'editor: il disco è privato, passa sempre da qui. */
    public function immagine(TesseraTemplate $template, string $nome): BinaryFileResponse
    {
        Gate::authorize('update', $template);
        $percorso = $this->sfondo->file($template)[$nome] ?? null;
        abort_if($percorso === null, 404);

        return response()->file($percorso, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    public function anteprima(DisegnoTesseraRequest $request, TesseraTemplate $template): Response
    {
        /** @var Associazione $associazione */
        $associazione = $template->associazione()->firstOrFail();

        return $this->anteprima->pdf(
            $associazione,
            $template,
            $request->disegno(),
            (string) $request->validated('esempio'),
            FormatoStampaTessera::from((string) $request->validated('formato')),
        );
    }

    /** Il font con cui dompdf stampa: con un altro l'editor non coinciderebbe con il PDF. */
    public function font(string $peso): BinaryFileResponse
    {
        abort_unless(isset(self::FONT[$peso]), 404);

        return response()->file(base_path('vendor/dompdf/dompdf/lib/fonts/'.self::FONT[$peso]), ['Content-Type' => 'font/ttf', 'Cache-Control' => 'private, max-age=604800']);
    }

    /** @return array{url: string, avviso: string|null} */
    private function datiSfondo(TesseraTemplate $template, string $nome, string $percorso): array
    {
        return ['url' => route('tessere.disegno.file', [$template, $nome]), 'avviso' => $this->sfondo->avviso($percorso)];
    }
}

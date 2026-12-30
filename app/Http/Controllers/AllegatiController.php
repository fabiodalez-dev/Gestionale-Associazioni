<?php

namespace App\Http\Controllers;

use App\Models\Abilitazione;
use App\Models\Bando;
use App\Models\DocumentoSafeguarding;
use App\Models\FatturaRicevuta;
use App\Models\InterventoAttrezzatura;
use App\Models\ManifestazioneSorte;
use App\Models\Movimento;
use App\Models\PolizzaVolontari;
use App\Models\PraticaRegistro;
use App\Models\Progetto;
use App\Models\RaccoltaFondi;
use App\Models\RegistrazioneProtocollo;
use App\Models\ResponsabileSafeguarding;
use App\Models\RimborsoSpese;
use App\Models\RispostaModulo;
use App\Models\Riunione;
use App\Models\Sinistro;
use App\Models\Verbale;
use App\Models\ViolazioneDati;
use App\Services\ApiV1\WebhookInUscita;
use App\Services\Economia\ChiusuraEsercizio;
use App\Support\Media\CaricaAllegato;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Allegati di verbali, riunioni e progetti (trait HaAllegati). Il modello si
 * risolve con lo scope di tenant attivo; elenco e download richiedono
 * "view", caricamento ed eliminazione "update" sulla policy del modello.
 */
class AllegatiController extends Controller
{
    /** tipo nell'URL => [classe, etichetta, rotta della scheda] */
    public const TIPI = [
        'verbali' => [Verbale::class, 'Verbale', 'verbali.index'],
        'riunioni' => [Riunione::class, 'Riunione', 'riunioni.show'],
        'progetti' => [Progetto::class, 'Progetto', 'progetti.show'],
        'fatture-ricevute' => [FatturaRicevuta::class, 'Fattura ricevuta', 'fatture-ricevute.index'],
        'movimenti' => [Movimento::class, 'Movimento', 'prima-nota.index'],
        'raccolte' => [RaccoltaFondi::class, 'Raccolta fondi', 'raccolte.show'],
        'rimborsi' => [RimborsoSpese::class, 'Rimborso spese', 'rimborsi.show'],
        'polizze' => [PolizzaVolontari::class, 'Polizza dei volontari', 'registro-volontari.index'],
        'protocollo' => [RegistrazioneProtocollo::class, 'Protocollo', 'protocollo.index'],
        'pratiche' => [PraticaRegistro::class, 'Pratica', 'pratiche.show'],
        'safeguarding' => [DocumentoSafeguarding::class, 'Documento safeguarding', 'safeguarding.index'],
        'responsabile-safeguarding' => [ResponsabileSafeguarding::class, 'Responsabile safeguarding', 'safeguarding.index'],
        'violazioni' => [ViolazioneDati::class, 'Violazione dei dati', 'privacy-registri.violazioni.edit'],
        'abilitazioni' => [Abilitazione::class, 'Abilitazione', 'abilitazioni.index'],
        'sinistri' => [Sinistro::class, 'Infortunio', 'infortuni.edit'],
        'sorte' => [ManifestazioneSorte::class, 'Lotteria o pesca', 'sorte.show'],
        'risposte-modulo' => [RispostaModulo::class, 'Risposta', 'moduli-online.index'],
        'bandi' => [Bando::class, 'Bando', 'bandi.show'],
        'interventi-attrezzatura' => [InterventoAttrezzatura::class, 'Intervento', 'attrezzature.show'],
    ];

    public const ESTENSIONI = 'pdf,doc,docx,odt,xls,xlsx,ods,ppt,pptx,odp,txt,csv,jpg,jpeg,png,webp,zip,eml';

    public function index(string $tipo, string $id): View
    {
        $modello = $this->modello($tipo, $id);
        Gate::authorize('view', $modello);

        return view('allegati.index', [
            'tipo' => $tipo,
            'modello' => $modello,
            'etichetta' => self::TIPI[$tipo][1],
            'titolo' => $this->titolo($modello),
            'urlScheda' => in_array(self::TIPI[$tipo][2], ['verbali.index', 'prima-nota.index', 'abilitazioni.index', 'moduli-online.index'], true) ? route(self::TIPI[$tipo][2]) : route(self::TIPI[$tipo][2], $modello instanceof InterventoAttrezzatura ? $modello->attrezzatura_id : $modello),
        ]);
    }

    public function store(Request $request, string $tipo, string $id): RedirectResponse
    {
        $modello = $this->modello($tipo, $id);
        Gate::authorize('update', $modello);
        // Di un controllo riservato si tiene solo la data: niente file, per nessuno
        abort_if($modello instanceof Abilitazione && $modello->tipo?->riservata !== false, 403);

        $request->validate([
            'file' => ['required', 'file', 'mimes:'.self::ESTENSIONI, 'max:20480'],
        ], [
            'file.mimes' => 'Tipo di file non ammesso.',
            'file.max' => 'Il file supera i 20 MB.',
        ]);

        // Nella transazione resta valido il controllo sul verbale non ancora firmato
        DB::transaction(fn () => CaricaAllegato::su($modello, $request->file('file'), $request->user()?->getAuthIdentifier()));

        return back()->with('success', 'Allegato caricato.');
    }

    public function download(string $tipo, string $id, int $media): StreamedResponse
    {
        $modello = $this->modello($tipo, $id);
        Gate::authorize('view', $modello);

        $allegato = $this->allegato($modello, $media);
        if ($modello instanceof Sinistro) {
            // Referti e dati sulla salute: resta traccia di chi li scarica
            activity('accessi')->causedBy(auth()->user())->performedOn($modello)->event('scaricato')->log('Allegato di un infortunio scaricato');
        }

        return response()->streamDownload(function () use ($allegato): void {
            $stream = $allegato->stream();
            fpassthru($stream);
            fclose($stream);
        }, self::nomeAllegato($allegato), ['Content-Type' => $allegato->mime_type ?: 'application/octet-stream']);
    }

    /**
     * Nome mostrato e proposto al download: quello originale (solo
     * etichetta); per gli allegati caricati prima, il nome del file su disco.
     */
    public static function nomeAllegato(Media $allegato): string
    {
        $nome = $allegato->getCustomProperty('nome_originale');

        return is_string($nome) && $nome !== '' ? $nome : CaricaAllegato::etichetta((string) $allegato->file_name);
    }

    /** Il modulo firmato di un rimborso su carta: senza, la richiesta non avrebbe la dichiarazione. */
    public static function daConservare(Media $allegato): bool
    {
        return (bool) $allegato->getCustomProperty(RimborsoSpese::MODULO_FIRMATO);
    }

    public function destroy(string $tipo, string $id, int $media): RedirectResponse
    {
        $modello = $this->modello($tipo, $id);
        Gate::authorize('update', $modello);

        DB::transaction(function () use ($modello, $media): void {
            // I giustificativi di un esercizio chiuso restano: se ne possono solo
            // aggiungere. Vale anche per la fattura o il rimborso del movimento
            $movimenti = $modello instanceof Movimento
                ? collect([$modello])
                : Movimento::query()->withoutGlobalScope('sede')->whereMorphedTo('origine', $modello)->get();
            foreach ($movimenti as $movimento) {
                ChiusuraEsercizio::controllaGiorno($movimento->associazione_id, $movimento->data->toDateString());
            }
            $allegato = $this->allegato($modello, $media);
            if (self::daConservare($allegato)) {
                throw ValidationException::withMessages(['file' => 'Il modulo firmato dal volontario non si elimina: è la sua dichiarazione. Se è sbagliato, rifiuta il rimborso e registralo di nuovo.']);
            }
            $allegato->delete();
            app(WebhookInUscita::class)->allegatiCambiati($modello);
        });

        return back()->with('success', 'Allegato eliminato.');
    }

    /**
     * @return Model&HasMedia
     */
    private function modello(string $tipo, string $id): Model
    {
        abort_unless(array_key_exists($tipo, self::TIPI), 404);

        /** @var class-string<Model&HasMedia> $classe */
        $classe = self::TIPI[$tipo][0];

        return $classe === Abilitazione::class ? Abilitazione::trova($id) : $classe::query()->findOrFail($id);
    }

    private function allegato(Model&HasMedia $modello, int $id): Media
    {
        $media = $modello->getMedia(Verbale::COLLEZIONE_ALLEGATI)->firstWhere('id', $id);
        abort_if($media === null, 404);

        return $media;
    }

    private function titolo(Model $modello): string
    {
        return (string) ($modello->getAttribute('titolo') ?? $modello->getAttribute('nome') ?? $modello->getAttribute('descrizione') ?? '');
    }
}

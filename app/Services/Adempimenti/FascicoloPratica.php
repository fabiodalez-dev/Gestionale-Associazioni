<?php

namespace App\Services\Adempimenti;

use App\Http\Controllers\AllegatiController;
use App\Models\Associazione;
use App\Models\BilancioSociale;
use App\Models\Esercizio;
use App\Models\PraticaRegistro;
use App\Models\RaccoltaFondi;
use App\Models\RendicontoCassa;
use App\Models\Utente;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\GiustificativiAnno;
use App\Services\Economia\PdfContabili;
use App\Services\Economia\RendicontoPerCassa;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Pdf\PdfArchivio;
use App\Services\Relazioni\BilancioSocialeService;
use App\Services\Verbali\PdfVerbale;
use Barryvdh\DomPDF\PDF;
use Closure;
use Exception;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Quello che serve per presentare una pratica, in uno ZIP: dati da copiare sul
 * portale, allegati e, per il deposito del bilancio, i documenti che il
 * gestionale sa già fare (#406). Chi scarica trova solo ciò che può vedere, e
 * il LEGGIMI dice che cosa manca e perché.
 */
class FascicoloPratica
{
    /** @var list<string> */
    private array $presenti = [];

    /** @var list<string> */
    private array $mancanti = [];

    /** @var list<string> */
    private array $controlli = [];

    public function __construct(
        private readonly DatiRegistri $dati,
        private readonly GiustificativiAnno $tabelle,
        private readonly PdfContabili $contabili,
        private readonly PdfVerbale $verbali,
        private readonly BilancioSocialeService $bilanci,
        private readonly PdfABlocchi $temporanei,
    ) {}

    /**
     * @param  'D'|'E'  $modello  del rendiconto per cassa
     * @return array{percorso: string, documenti: int} lo ZIP lo cancella la risposta
     */
    public function zip(PraticaRegistro $pratica, Associazione $associazione, Utente $utente, string $modello): array
    {
        $this->presenti = $this->mancanti = $this->controlli = [];
        $percorso = $this->temporanei->nuovaCartella().'/pratica.zip';
        $zip = new ZipArchive;
        if ($zip->open($percorso, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Impossibile creare lo ZIP della pratica.');
        }

        $righe = $this->dati->perPratica($associazione, $pratica);
        $this->aggiungi($zip, 'dati-portale.csv', $this->tabelle->csv([['Dato', 'Valore'], ...array_map(null, array_keys($righe), array_values($righe))]), 'i dati da copiare sul portale');
        foreach (array_keys($righe, '', true) as $etichetta) {
            $this->controlli[] = 'Tra i dati manca: '.$etichetta;
        }
        if ($pratica->tipo === 'sport') {
            $anno = $pratica->evento_il->year;
            $this->aggiungi($zip, "attivita-$anno.csv", $this->tabelle->csv([DatiRegistri::COLONNE_ATTIVITA, ...array_map(fn (array $a): array => array_map(strval(...), array_values($a)), $this->dati->attivita($anno))]), 'le attività dell\'anno');
        }
        if ($pratica->tipo === 'bilancio') {
            $this->bilancio($zip, $pratica, $associazione, $utente, $modello);
        }
        $this->allegati($zip, $pratica);
        $zip->addFromString('LEGGIMI.txt', $this->leggimi($pratica));
        if (! $zip->close()) {
            throw new RuntimeException('Impossibile completare lo ZIP della pratica.');
        }

        return ['percorso' => $percorso, 'documenti' => count($this->presenti)];
    }

    /** @param  'D'|'E'  $modello */
    private function bilancio(ZipArchive $zip, PraticaRegistro $pratica, Associazione $associazione, Utente $utente, string $modello): void
    {
        $calendario = CalendarioEsercizi::per($associazione);
        $anno = $calendario->corrente($pratica->evento_il);
        $esercizio = $calendario->etichetta($anno);

        if ($utente->can('viewAny', RendicontoCassa::class)) {
            $this->pdf($zip, "rendiconto-per-cassa-{$anno}-modello-{$modello}.pdf", fn (): PDF => $this->contabili->rendiconto($associazione, $anno, $modello), "il rendiconto per cassa dell'esercizio {$esercizio}, modello {$modello}");
            $this->controllaRendiconto(new RendicontoPerCassa($anno, $calendario));
        } else {
            $this->mancanti[] = 'Rendiconto per cassa: chi ha scaricato questo file non può vederlo';
        }

        $chiuso = Esercizio::chiusoIl($associazione->id, $calendario->al($anno));
        if ($chiuso === null) {
            $this->controlli[] = "L'esercizio {$esercizio} non è chiuso: gli importi possono ancora cambiare";
        }
        $verbale = $chiuso?->riunione?->verbale;
        match (true) {
            $verbale === null => $this->mancanti[] = 'Verbale di approvazione: nessun verbale collegato alla chiusura dell\'esercizio',
            ! $utente->can('view', $verbale) => $this->mancanti[] = 'Verbale di approvazione: chi ha scaricato questo file non può vederlo',
            ! $verbale->definitivo() => $this->mancanti[] = 'Verbale di approvazione: è ancora una bozza, va approvato o firmato',
            default => $this->pdf($zip, 'verbale-di-approvazione.pdf', fn (): PDF => $this->verbali->documento($verbale), 'il verbale dell\'assemblea che ha approvato il bilancio'),
        };

        $raccolte = RaccoltaFondi::query()->whereBetween('al', $calendario->giorni($anno))->orderBy('al')->orderBy('id')->get();
        $visibili = $raccolte->filter(fn (RaccoltaFondi $r): bool => $utente->can('view', $r))->values();
        foreach ($visibili as $i => $raccolta) {
            $this->pdf($zip, sprintf('raccolte-fondi/%02d-%s.pdf', $i + 1, Str::limit(Str::slug($raccolta->nome), 60, '') ?: 'raccolta'), fn (): PDF => $this->contabili->raccolta($associazione, $raccolta), 'il rendiconto della raccolta fondi «'.$raccolta->nome.'»');
        }
        if ($visibili->count() < $raccolte->count()) {
            $this->mancanti[] = 'Rendiconti delle raccolte fondi: chi ha scaricato questo file non può vederli';
        } elseif ($raccolte->isEmpty()) {
            $this->mancanti[] = 'Rendiconti delle raccolte fondi: nessuna raccolta finita in questo esercizio';
        }

        $sociale = BilancioSociale::query()->where('anno', $anno)->first();
        match (true) {
            $sociale === null => $this->mancanti[] = 'Bilancio sociale: non c\'è (serve solo agli enti obbligati)',
            ! $utente->can('view', $sociale) => $this->mancanti[] = 'Bilancio sociale: chi ha scaricato questo file non può vederlo',
            $sociale->stato === BilancioSociale::STATO_BOZZA => $this->mancanti[] = 'Bilancio sociale: è ancora una bozza',
            default => $this->pdf($zip, "bilancio-sociale-{$anno}.pdf", fn (): PDF => $this->bilanci->pdf($sociale, $associazione), 'il bilancio sociale'),
        };
    }

    private function controllaRendiconto(RendicontoPerCassa $rendiconto): void
    {
        $fuori = $rendiconto->daClassificare()['numero'];
        if ($fuori > 0) {
            $this->controlli[] = $fuori === 1 ? 'Rendiconto: 1 movimento senza voce non è compreso' : "Rendiconto: {$fuori} movimenti senza voce non sono compresi";
        }
        $differenza = $rendiconto->differenza();
        if ($differenza === null) {
            $this->controlli[] = 'Rendiconto: mancano i saldi di cassa e banca';
        } elseif (abs($differenza) >= 0.005) {
            $this->controlli[] = 'Rendiconto: i saldi non tornano per € '.number_format($differenza, 2, ',', '.');
        }
    }

    private function allegati(ZipArchive $zip, PraticaRegistro $pratica): void
    {
        foreach ($pratica->getMedia(PraticaRegistro::COLLEZIONE_ALLEGATI)->values() as $i => $media) {
            $nome = AllegatiController::nomeAllegato($media);
            $disco = Storage::disk($media->disk);
            if (! $disco->exists($media->getPathRelativeToRoot())) {
                $this->mancanti[] = "Allegato «{$nome}»: il file non c'è più";

                continue;
            }
            $estensione = strtolower(pathinfo((string) $media->file_name, PATHINFO_EXTENSION));
            $dentro = sprintf('allegati/%02d-%s', $i + 1, Str::limit(Str::slug(pathinfo($nome, PATHINFO_FILENAME)), 80, '') ?: 'allegato').($estensione !== '' ? '.'.$estensione : '');
            $zip->addFile($disco->path($media->getPathRelativeToRoot()), $dentro);
            $this->presenti[] = $dentro.': allegato della pratica, così com\'è stato caricato';
        }
    }

    /**
     * In PDF/A; se il contenuto non lo permette, in PDF normale e con l'avviso:
     * un documento non deve fermare gli altri, e un verbale firmato non si può ritoccare.
     *
     * @param  Closure(): PDF  $crea
     */
    private function pdf(ZipArchive $zip, string $nome, Closure $crea, string $cosa): void
    {
        try {
            $contenuto = PdfArchivio::output($crea());
        } catch (Exception) {
            // Rifatto da capo: quello di prima resta in modalità archivio. Se non riesce nemmeno così, l'errore è un altro
            $contenuto = $crea()->output();
            $this->controlli[] = "{$nome} non è in PDF/A, perché contiene un simbolo (per esempio un'emoji o un punto elenco copiato da Word) o un'immagine in quadricromia che quel formato non ammette: convertilo prima dell'invio";
        }
        $this->aggiungi($zip, $nome, $contenuto, $cosa);
    }

    private function aggiungi(ZipArchive $zip, string $nome, string $contenuto, string $cosa): void
    {
        $zip->addFromString($nome, $contenuto);
        $this->presenti[] = $nome.': '.$cosa;
    }

    private function leggimi(PraticaRegistro $pratica): string
    {
        $documenti = PraticaRegistro::TIPI[$pratica->tipo]['documenti'] ?? [];
        $fatti = $pratica->documenti ?? [];
        $elenco = fn (string $titolo, array $righe): array => $righe === [] ? [] : ['', $titolo, ...array_map(fn (string $r): string => '- '.$r, $righe)];

        return "\u{FEFF}".implode("\r\n", [
            $pratica->nome(),
            (PraticaRegistro::TIPI[$pratica->tipo]['evento'] ?? 'Data').': '.$pratica->evento_il->format('d/m/Y')
                .($pratica->entro() !== null ? '. Da inviare entro il '.$pratica->entro()->format('d/m/Y') : ''),
            'Preparato il '.now('Europe/Rome')->format('d/m/Y \a\l\l\e H:i').'. L\'invio si fa sul portale.',
            ...$elenco('In questo file:', $this->presenti),
            ...$elenco('Non ci sono:', $this->mancanti),
            ...$elenco('Da controllare prima dell\'invio:', $this->controlli),
            ...$elenco('Documenti chiesti per la pratica (x = segnato come pronto):', array_map(fn (int $i): string => (in_array($i, $fatti, true) ? '[x] ' : '[ ] ').$documenti[$i], array_keys($documenti))),
            '',
            'Il portale chiede file PDF/A. Quelli preparati dal gestionale sono in PDF/A-3b, tranne quelli indicati qui sopra, ma non sono passati da un validatore: se il portale ne rifiuta uno, controllalo con veraPDF, che è gratuito. Gli allegati restano come sono stati caricati: se non sono PDF/A, convertili, per esempio con LibreOffice.',
        ])."\r\n";
    }
}

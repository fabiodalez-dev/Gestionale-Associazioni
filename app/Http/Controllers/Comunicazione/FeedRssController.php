<?php

namespace App\Http\Controllers\Comunicazione;

use App\Http\Controllers\Controller;
use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Evento;
use App\Support\OraItaliana;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use XMLWriter;

/**
 * Feed RSS 2.0 del mini-sito pubblico (issue #41): GET /a/{slug}/feed.xml.
 *
 * Contiene i prossimi eventi pubblicati aperti a tutti (esclusi i
 * riservati ai soci) e gli annunci pubblici della sezione Novità. L'XML è
 * scritto con XMLWriter, che fa l'escape dei testi da sé.
 */
class FeedRssController extends Controller
{
    /** Quanti eventi e quanti annunci al massimo nel feed. */
    public const MAX_EVENTI = 20;

    public const MAX_ANNUNCI = 20;

    public function __invoke(Associazione $associazione): Response
    {
        $eventi = Evento::query()
            ->withoutGlobalScope('sede')
            ->forAssociazione($associazione->id)
            ->pubblici()
            ->where('data_evento', '>=', OraItaliana::adesso())
            ->orderBy('data_evento')
            ->limit(self::MAX_EVENTI)
            ->get();

        $annunci = Annuncio::query()
            ->forAssociazione($associazione->id)
            ->pubblici()
            ->orderByDesc('pubblicato_dal')
            ->limit(self::MAX_ANNUNCI)
            ->get();

        // Posizione di ogni annuncio nella pagina Novità (paginata e con gli
        // annunci in evidenza in testa): il link punta alla pagina che lo contiene
        $posizioni = $annunci->isEmpty() ? [] : array_flip(
            NovitaPubblicheController::elenco($associazione)->pluck('id')->map(fn ($id) => (string) $id)->all()
        );

        $home = route('pubblico.home.show', $associazione->slug);
        $descrizione = $this->testo($associazione->descrizione_pubblica) ?? 'Eventi e novità di '.$associazione->nome;

        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('rss');
        $xml->writeAttribute('version', '2.0');
        $xml->writeAttribute('xmlns:atom', 'http://www.w3.org/2005/Atom');
        $xml->startElement('channel');
        $xml->writeElement('title', $associazione->nome);
        $xml->writeElement('link', $home);
        $xml->writeElement('description', $descrizione);
        $xml->writeElement('language', 'it-it');

        $xml->startElement('atom:link');
        $xml->writeAttribute('href', route('pubblico.feed', $associazione->slug));
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('type', 'application/rss+xml');
        $xml->endElement();

        $date = $eventi->pluck('created_at')->merge($annunci->map(fn (Annuncio $annuncio) => $annuncio->pubblicatoDalConFuso()))->filter();
        if ($date->isNotEmpty()) {
            $xml->writeElement('lastBuildDate', $date->max()->toRssString());
        }

        foreach ($eventi as $evento) {
            $dettagli = array_filter([
                'Quando: '.$evento->data_evento->format('d/m/Y H:i'),
                filled($evento->luogo) ? 'Dove: '.$evento->luogo : null,
            ]);

            $xml->startElement('item');
            $xml->writeElement('title', ($evento->isAnnullato() ? 'Annullato: ' : '').$evento->titolo);
            $xml->writeElement('link', route('pubblico.eventi.show', ['associazione' => $associazione->slug, 'evento' => $evento->id]));
            $xml->startElement('guid');
            $xml->writeAttribute('isPermaLink', 'false');
            $xml->text('evento-'.$evento->id);
            $xml->endElement();
            $xml->writeElement('description', trim(implode("\n", $dettagli)."\n\n".($this->testo($evento->descrizione) ?? '')));
            $xml->writeElement('category', 'Eventi');
            if ($evento->created_at !== null) {
                $xml->writeElement('pubDate', $evento->created_at->toRssString());
            }
            $xml->endElement();
        }

        foreach ($annunci as $annuncio) {
            $xml->startElement('item');
            $xml->writeElement('title', (string) $annuncio->titolo);
            $xml->writeElement('link', NovitaPubblicheController::urlAnnuncio($associazione, $annuncio, $posizioni));
            $xml->startElement('guid');
            $xml->writeAttribute('isPermaLink', 'false');
            $xml->text('annuncio-'.$annuncio->id);
            $xml->endElement();
            $xml->writeElement('description', $annuncio->corpoHtmlPerPagina());
            $xml->writeElement('category', 'Novità');
            $pubblicato = $annuncio->pubblicatoDalConFuso();
            if ($pubblicato !== null) {
                $xml->writeElement('pubDate', $pubblicato->toRssString());
            }
            $xml->endElement();
        }

        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        return response($xml->outputMemory(), 200, [
            'Content-Type' => 'application/rss+xml; charset=UTF-8',
        ]);
    }

    /**
     * Testo semplice: senza tag, con gli spazi compattati.
     */
    protected function testo(?string $valore): ?string
    {
        if (blank($valore)) {
            return null;
        }

        $testo = trim((string) preg_replace('/[ \t]+/u', ' ', html_entity_decode(strip_tags((string) $valore), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return $testo === '' ? null : Str::limit($testo, 2000, '…');
    }
}

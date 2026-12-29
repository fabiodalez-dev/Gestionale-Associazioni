<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Mansione;
use App\Models\RaccoltaFondi;
use App\Services\Asd\IscrizioneCorsoOnline;
use App\Support\OraItaliana;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use XMLWriter;

/**
 * Sitemap XML del mini-sito pubblico (issue #39).
 *
 * - GET /sitemap.xml: sitemapindex con una sitemap per ogni associazione
 *   visibile (attiva e con il frontend pubblico acceso).
 * - GET /a/{slug}/sitemap.xml: urlset con le pagine fisse del mini-sito e
 *   gli eventi pubblicati aperti a tutti (non solo_soci), futuri o degli
 *   ultimi GIORNI_EVENTI_RECENTI giorni.
 *
 * Ogni query filtra esplicitamente per associazione_id e ignora lo scope
 * di tenant della sessione: un utente dello staff loggato nello stesso
 * browser non deve cambiare il contenuto della sitemap.
 */
class SitemapController extends Controller
{
    /** Eventi passati da tenere in sitemap (giorni). */
    public const GIORNI_EVENTI_RECENTI = 90;

    private const NS_SITEMAP = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    public function indice(): Response
    {
        $associazioni = Associazione::query()
            ->visibiliPubblicamente()
            ->whereNotNull('slug')
            ->orderBy('nome')
            ->get();

        $xml = $this->apri('sitemapindex');

        foreach ($associazioni as $associazione) {
            $xml->startElement('sitemap');
            $xml->writeElement('loc', route('pubblico.sitemap', $associazione->slug));
            $xml->writeElement('lastmod', $this->ultimaModifica($associazione)->toAtomString());
            $xml->endElement();
        }

        return $this->risposta($xml);
    }

    public function associazione(Associazione $associazione): Response
    {
        // RisolviTenantPubblico esclude già le associazioni non visibili:
        // il controllo resta per chi chiamasse il controller da altre rotte
        abort_unless($associazione->isVisibilePubblicamente(), 404);

        $slug = $associazione->slug;
        $lastmod = $associazione->updated_at ?? now();

        $pagine = [
            'pubblico.home.show' => ['daily', '1.0'],
            'pubblico.eventi.index' => ['daily', '0.9'],
            'pubblico.calendario' => ['daily', '0.7'],
            'pubblico.novita' => ['weekly', '0.7'],
            'pubblico.trasparenza' => ['monthly', '0.5'],
            'pubblico.dona.show' => ['monthly', '0.5'],
        ];

        if ($associazione->iscrizioni()->iscrizioni_socio_aperte) {
            $pagine['pubblico.iscriviti'] = ['monthly', '0.6'];
        }

        if (Mansione::allTenants()->where('associazione_id', $associazione->id)->where('pubblica', true)->exists()) {
            $pagine['pubblico.volontariato.index'] = ['weekly', '0.6'];
        }

        $xml = $this->apri('urlset');

        foreach ($pagine as $rotta => [$frequenza, $priorita]) {
            if (Route::has($rotta)) {
                $this->url($xml, route($rotta, $slug), $lastmod, $frequenza, $priorita);
            }
        }

        $corsi = app(IscrizioneCorsoOnline::class)->catalogo($associazione, sito: true)->get(['id', 'updated_at']);
        if ($corsi->isNotEmpty()) {
            $this->url($xml, route('pubblico.corsi.index', $slug), $lastmod, 'weekly', '0.8');
        }
        foreach ($corsi as $corso) {
            $this->url($xml, route('pubblico.corsi.show', [$slug, $corso->id]), $corso->updated_at ?? $lastmod, 'weekly', '0.7');
        }

        foreach (RaccoltaFondi::allTenants()->where('associazione_id', $associazione->id)->aperte()->get(['id', 'updated_at']) as $raccolta) {
            $this->url($xml, route('pubblico.raccolte.show', [$slug, $raccolta->id]), $raccolta->updated_at ?? $lastmod, 'daily', '0.6');
        }

        $eventi = $this->eventi($associazione)
            ->where('data_evento', '>=', now()->subDays(self::GIORNI_EVENTI_RECENTI))
            ->orderBy('data_evento')
            ->get(['id', 'data_evento', 'updated_at']);

        foreach ($eventi as $evento) {
            $this->url(
                $xml,
                route('pubblico.eventi.show', ['associazione' => $slug, 'evento' => $evento->id]),
                $evento->updated_at ?? $lastmod,
                $evento->data_evento->gt(OraItaliana::adesso()) ? 'weekly' : 'monthly',
                $evento->data_evento->gt(OraItaliana::adesso()) ? '0.8' : '0.3',
            );
        }

        return $this->risposta($xml);
    }

    /**
     * Eventi pubblicati aperti a tutti del tenant, senza lo scope della sessione.
     *
     * @return Builder<Evento>
     */
    protected function eventi(Associazione $associazione): Builder
    {
        return Evento::query()
            ->withoutGlobalScope('sede')
            ->forAssociazione($associazione->id)
            ->pubblici();
    }

    /**
     * Ultima modifica del mini-sito: la più recente tra associazione,
     * eventi pubblici e annunci pubblici.
     */
    protected function ultimaModifica(Associazione $associazione): CarbonInterface
    {
        $date = array_filter([
            $associazione->updated_at,
            $this->eventi($associazione)->max('updated_at'),
            Annuncio::query()->forAssociazione($associazione->id)->pubblici()->max('updated_at'),
        ]);

        if ($date === []) {
            return now();
        }

        return collect($date)
            ->map(fn ($data) => $data instanceof CarbonInterface ? $data : Carbon::parse($data))
            ->sortDesc()
            ->first();
    }

    /**
     * GET /robots.txt: accesso libero più l'indirizzo della sitemap
     * (sostituisce il file statico public/robots.txt).
     */
    public function robots(): Response
    {
        $testo = "User-agent: *\nDisallow:\n\nSitemap: ".url('/sitemap.xml')."\n";

        return response($testo, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    protected function apri(string $radice): XMLWriter
    {
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNs(null, $radice, self::NS_SITEMAP);

        return $xml;
    }

    protected function url(XMLWriter $xml, string $loc, CarbonInterface $lastmod, string $frequenza, string $priorita): void
    {
        $xml->startElement('url');
        $xml->writeElement('loc', $loc);
        $xml->writeElement('lastmod', $lastmod->toAtomString());
        $xml->writeElement('changefreq', $frequenza);
        $xml->writeElement('priority', $priorita);
        $xml->endElement();
    }

    protected function risposta(XMLWriter $xml): Response
    {
        $xml->endElement();
        $xml->endDocument();

        return response($xml->outputMemory(), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }
}

<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Evento;
use App\Services\Eventi\ImmagineSocialEvento;
use App\Support\OraItaliana;
use App\Support\PaginaIncorporata;
use App\Support\RitornoSito;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as RispostaHttp;
use Throwable;

/**
 * Catalogo eventi del frontend pubblico: lista e dettaglio dei SOLI
 * eventi pubblicati del tenant corrente (bozze/archiviati → 404).
 */
class CatalogoEventiController extends Controller
{
    /** Header con cui il JavaScript del catalogo chiede solo l'elenco. */
    public const HEADER_ELENCO = 'X-Elenco-Eventi';

    public const PER_PAGINA = 12;

    private const PERIODI = ['settimana', 'mese', 'intervallo'];

    /**
     * Catalogo con ricerca e filtri (#46): testo, periodo, gratuiti o a
     * pagamento, solo con posti liberi. I filtri stanno nell'URL; senza
     * JavaScript è un form GET, con JavaScript la stessa rotta restituisce
     * solo l'elenco. I parametri non validi vengono ignorati, senza 422.
     */
    public function index(Request $request, Associazione $associazione): Response
    {
        RitornoSito::ricorda($associazione, $request);
        $filtri = $this->filtri($request);

        $query = Evento::query()
            ->where('associazione_id', $associazione->id)
            ->pubblicati()
            ->where('data_evento', '>=', OraItaliana::adesso())
            ->conPostiOccupati()
            ->with('media')
            ->orderBy('data_evento');

        foreach (preg_split('/\s+/u', $filtri['q'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $parola) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $parola).'%';
            $query->where(fn (Builder $w) => $w
                ->whereRaw("titolo LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("descrizione LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("luogo LIKE ? ESCAPE '!'", [$like]));
        }

        [$dal, $al] = $this->intervallo($filtri);
        if ($dal !== null) {
            $query->where('data_evento', '>=', $dal);
        }
        if ($al !== null) {
            $query->where('data_evento', '<=', $al);
        }

        // Stessa soglia di Evento::isAPagamento() (prezzo > 0)
        if ($filtri['prezzo'] === 'gratuiti') {
            $query->where(fn (Builder $w) => $w->whereNull('prezzo')->orWhere('prezzo', '<=', 0));
        } elseif ($filtri['prezzo'] === 'a_pagamento') {
            $query->where('prezzo', '>', 0);
        }

        if ($filtri['disponibili']) {
            $query->conPostiLiberi();
        }

        $dati = [
            'associazione' => $associazione,
            'eventi' => $query->withExists(['tariffe' => fn (Builder $q) => $q->where('attiva', true)->where('extra', false)])->paginate(self::PER_PAGINA)->withQueryString(),
            'filtri' => $filtri,
            'dentro' => PaginaIncorporata::restaDentro($request, $associazione),
            'filtriAttivi' => $filtri['q'] !== '' || $filtri['periodo'] !== '' || $filtri['prezzo'] !== '' || $filtri['disponibili'],
        ];

        $vista = $request->header(self::HEADER_ELENCO) === '1' ? 'pubblico.eventi._elenco' : 'pubblico.eventi.index';

        return response()->view($vista, $dati)->header('Vary', self::HEADER_ELENCO, false);
    }

    public function show(Request $request, Associazione $associazione, Evento $evento, ImmagineSocialEvento $immagini): View
    {
        $this->verificaVisibile($associazione, $evento);
        RitornoSito::ricorda($associazione, $request);
        $evento->setRelation('associazione', $associazione);

        return view('pubblico.eventi.show', [
            'associazione' => $associazione,
            'evento' => $evento,
            'postiDisponibili' => $evento->postiDisponibili(),
            // null se il server non può generarla (GD/FreeType assenti): il layout usa il logo.
            // ?v=chiave: a ogni modifica l'URL cambia, così browser, proxy e crawler social
            // (che mettono in cache per URL) non servono la versione vecchia
            'immagineSocial' => $immagini->disponibile()
                ? route('pubblico.eventi.immagine-social', ['associazione' => $associazione->slug, 'evento' => $evento->id, 'v' => $immagini->chiave($evento)])
                : null,
        ]);
    }

    /**
     * Immagine Open Graph 1200x630 dell'evento, generata al primo accesso e
     * poi servita dalla cache su disco. L'ETag è la chiave dei contenuti:
     * richiesta con ?v= uguale alla chiave attuale è immutabile (un anno),
     * altrimenti (URL senza versione o versione vecchia) un giorno.
     * Se il server non può generarla (GD/FreeType assenti, errore di GD)
     * ripiega sull'immagine predefinita: redirect al logo, altrimenti 404.
     */
    public function immagineSocial(Request $request, Associazione $associazione, Evento $evento, ImmagineSocialEvento $immagini): RispostaHttp
    {
        $this->verificaVisibile($associazione, $evento);
        $evento->setRelation('associazione', $associazione);

        if (! $immagini->disponibile()) {
            return $this->immaginePredefinita($associazione);
        }

        try {
            $file = $immagini->percorso($evento);
        } catch (Throwable $e) {
            report($e);

            return $this->immaginePredefinita($associazione);
        }

        $chiave = $immagini->chiave($evento);
        $versionata = $request->query('v') === $chiave;
        $risposta = response()->file($file, [
            'Content-Type' => 'image/png',
            'Cache-Control' => $versionata ? 'public, max-age=31536000, immutable' : 'public, max-age=86400',
        ]);
        $risposta->setEtag($chiave);
        $risposta->isNotModified($request);

        return $risposta;
    }

    /** Ripiego dell'immagine social: il logo dell'associazione, se c'è. */
    private function immaginePredefinita(Associazione $associazione): RispostaHttp
    {
        $logo = $associazione->moduli()->mostra_logo ? $associazione->logoUrl() : null;
        abort_if(blank($logo), 404);

        return redirect()->to((string) $logo, 302, ['Cache-Control' => 'no-cache']);
    }

    /**
     * Filtri dalla query string, normalizzati: un valore non valido vale
     * come filtro assente.
     *
     * @return array{q: string, periodo: string, dal: string, al: string, prezzo: string, disponibili: bool}
     */
    private function filtri(Request $request): array
    {
        $testo = fn (string $chiave): string => is_string($request->query($chiave)) ? trim((string) $request->query($chiave)) : '';

        $periodo = $testo('periodo');
        $prezzo = $testo('prezzo');
        $dal = $this->data($testo('dal')) !== null ? $testo('dal') : '';
        $al = $this->data($testo('al')) !== null ? $testo('al') : '';

        if ($periodo === 'intervallo' && ($dal === '' && $al === '' || ($dal !== '' && $al !== '' && $dal > $al))) {
            $periodo = '';
        }
        if (! in_array($periodo, self::PERIODI, true)) {
            $periodo = '';
        }

        return [
            'q' => mb_substr($testo('q'), 0, 100),
            'periodo' => $periodo,
            'dal' => $periodo === 'intervallo' ? $dal : '',
            'al' => $periodo === 'intervallo' ? $al : '',
            'prezzo' => in_array($prezzo, ['gratuiti', 'a_pagamento'], true) ? $prezzo : '',
            'disponibili' => $testo('disponibili') === '1',
        ];
    }

    /**
     * @param  array{periodo: string, dal: string, al: string}  $filtri
     * @return array{0: ?CarbonInterface, 1: ?CarbonInterface}
     */
    private function intervallo(array $filtri): array
    {
        return match ($filtri['periodo']) {
            'settimana' => [null, OraItaliana::adesso()->endOfWeek()],
            'mese' => [null, OraItaliana::adesso()->endOfMonth()],
            'intervallo' => [$this->data($filtri['dal'])?->startOfDay(), $this->data($filtri['al'])?->endOfDay()],
            default => [null, null],
        };
    }

    /** Data AAAA-MM-GG valida, altrimenti null. */
    private function data(string $valore): ?Carbon
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valore, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $valore)->startOfDay();
    }

    /**
     * 404 uniforme: evento di un altro tenant o non pubblicato. Check
     * esplicito perché il binding implicito può risolversi prima che
     * RisolviTenantPubblico abbia bindato il tenant.
     */
    private function verificaVisibile(Associazione $associazione, Evento $evento): void
    {
        abort_if($evento->associazione_id !== $associazione->id, 404);
        abort_unless($evento->stato_pubblicazione === Evento::STATO_PUBBLICATO, 404);
    }
}

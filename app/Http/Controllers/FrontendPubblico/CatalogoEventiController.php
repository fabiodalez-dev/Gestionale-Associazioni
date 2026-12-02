<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Evento;
use App\Services\Eventi\ImmagineSocialEvento;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Catalogo eventi del frontend pubblico: lista e dettaglio dei SOLI
 * eventi pubblicati del tenant corrente (bozze/archiviati → 404).
 */
class CatalogoEventiController extends Controller
{
    public function index(Associazione $associazione): View
    {
        $eventi = Evento::query()
            ->where('associazione_id', $associazione->id)
            ->pubblicati()
            ->where('data_evento', '>=', now())
            ->orderBy('data_evento')
            ->get();

        return view('pubblico.eventi.index', [
            'associazione' => $associazione,
            'eventi' => $eventi,
        ]);
    }

    public function show(Associazione $associazione, Evento $evento): View
    {
        $this->verificaVisibile($associazione, $evento);

        return view('pubblico.eventi.show', [
            'associazione' => $associazione,
            'evento' => $evento,
            'postiDisponibili' => $evento->postiDisponibili(),
        ]);
    }

    /**
     * Immagine Open Graph 1200x630 dell'evento, generata al primo accesso e
     * poi servita dalla cache su disco. L'ETag è la chiave dei contenuti.
     */
    public function immagineSocial(Request $request, Associazione $associazione, Evento $evento, ImmagineSocialEvento $immagini): BinaryFileResponse
    {
        $this->verificaVisibile($associazione, $evento);
        $evento->setRelation('associazione', $associazione);

        $chiave = $immagini->chiave($evento);
        $risposta = response()->file($immagini->percorso($evento), [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
        ]);
        $risposta->setEtag($chiave);
        $risposta->isNotModified($request);

        return $risposta;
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

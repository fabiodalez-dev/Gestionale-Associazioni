<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Services\FrontendPubblico\LlmsTxt;
use Illuminate\Http\Response;

/**
 * llms.txt della piattaforma (/llms.txt) e del mini-sito di ogni
 * associazione (/a/{slug}/llms.txt), issue #42.
 */
class LlmsTxtController extends Controller
{
    public function __construct(protected LlmsTxt $llms) {}

    public function piattaforma(): Response
    {
        return $this->risposta($this->llms->piattaforma());
    }

    public function associazione(Associazione $associazione): Response
    {
        // RisolviTenantPubblico esclude già sospese e frontend spenti
        abort_unless($associazione->isVisibilePubblicamente(), 404);

        return $this->risposta($this->llms->associazione($associazione));
    }

    protected function risposta(string $markdown): Response
    {
        return response($markdown, 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
        ]);
    }
}

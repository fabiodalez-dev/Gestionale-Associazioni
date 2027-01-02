<?php

namespace Tests\Feature\quote_pagamenti;

use App\Support\VersoIlPagamento;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Al gateway si arriva da una pagina: un reindirizzamento dopo l'invio di un
 * modulo lo bloccherebbe Chrome, per la CSP form-action 'self'. I quattro
 * percorsi (quota, più quote, prenotazione, donazione) sono provati nei loro test.
 */
class VersoIlPagamentoTest extends TestCase
{
    public function test_la_pagina_prosegue_da_sola_e_ha_un_pulsante(): void
    {
        Route::middleware('web')->post('/prova-pagamento', fn () => VersoIlPagamento::pagina('https://gateway.example/paga?a=1&b="x"'));

        $risposta = $this->post('/prova-pagamento')->assertVersoIlPagamento('https://gateway.example/paga?a=1&b="x"')
            ->assertSee('Vai al pagamento')->assertHeader('Cache-Control', 'no-store, private');

        // Lo script ha il nonce della risposta, altrimenti la CSP lo fermerebbe
        $csp = (string) $risposta->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("form-action 'self'", $csp);
        $this->assertSame(1, preg_match('/<script nonce="([^"]+)">location\.replace/', (string) $risposta->getContent(), $nonce));
        $this->assertStringContainsString("'nonce-{$nonce[1]}'", $csp);
    }

    public function test_nessun_modulo_reindirizza_a_un_altro_sito(): void
    {
        // Ammessi solo i passaggi aperti da un collegamento, dove form-action non vale
        $ammessi = ['AreaSoci/OidcController.php', 'Auth/AccessoEsternoController.php', 'Tessere/InvioTesseraController.php'];

        $trovati = collect(File::allFiles(app_path('Http/Controllers')))
            ->filter(fn ($file): bool => str_contains($file->getContents(), '->away('))
            ->map(fn ($file): string => str_replace('\\', '/', $file->getRelativePathname()))->sort()->values()->all();

        $this->assertSame($ammessi, $trovati);
        foreach (['accesso/google', 'accesso/oidc', 'area-soci/oidc', 'tessera-socio/{tessera}/{socio}/{formato}'] as $indirizzo) {
            $rotte = collect(Route::getRoutes()->getRoutes())->filter(fn ($rotta): bool => $rotta->uri() === $indirizzo);
            $this->assertCount(1, $rotte, $indirizzo);
            $this->assertNotContains('POST', $rotte->first()->methods(), $indirizzo);
        }
    }
}

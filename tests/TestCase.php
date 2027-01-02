<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        fake()->addProvider(new NomiDiProva);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Al pagamento si arriva da una pagina, non da un reindirizzamento che la CSP bloccherebbe
        TestResponse::macro('assertVersoIlPagamento', function (string $indirizzo): TestResponse {
            /** @var TestResponse $this */
            return $this->assertOk()->assertHeaderMissing('Location')
                ->assertSee('href="'.e($indirizzo).'" id="prosegui"', false)->assertSee("location.replace(document.getElementById('prosegui').href)", false);
        });
    }
}

<?php

namespace Tests\Feature\quote_pagamenti;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Laravel spegne il controllo CSRF durante le prove: qui è acceso, come sul sito vero. */
class WebhookSenzaCsrfTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->bind(PreventRequestForgery::class, fn (Application $app) => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    }

    public function test_il_controllo_e_acceso_per_i_moduli(): void
    {
        $this->post(route('login'))->assertStatus(419);
    }

    public function test_le_notifiche_dei_pagamenti_arrivano_al_controller_che_ne_verifica_la_firma(): void
    {
        // 400 è la risposta del controller a una notifica senza firma; con il controllo CSRF sarebbe 419
        $this->postJson(route('webhooks.stripe'), ['id' => 'evt_1'])->assertStatus(400);
        $this->postJson(route('webhooks.paypal'), ['id' => 'WH-1'])->assertStatus(400);
    }
}

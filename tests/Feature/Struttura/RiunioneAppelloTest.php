<?php

namespace Tests\Feature\Struttura;

use App\Models\Associazione;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Issue #51 — appello dell'assemblea con i lettori USB: la registrazione
 * risponde in JSON (esito, nome, messaggio, quorum) quando il client lo
 * chiede, e resta il redirect con messaggio flash per il form classico.
 */
class RiunioneAppelloTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
    }

    private function comeAdmin(): self
    {
        return $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @return array{0: Riunione, 1: Socio, 2: Tessera} */
    private function assembleaConAvente(array $attributiRiunione = []): array
    {
        $riunione = Riunione::factory()->assemblea()->create(['associazione_id' => $this->associazione->id, ...$attributiRiunione]);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'cognome' => 'Brustolon']);
        $tessera = Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id]);
        RiunionePartecipante::factory()->create([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => $riunione->id,
            'socio_id' => $socio->id,
            'carica_ruolo' => null,
        ]);

        return [$riunione, $socio, $tessera];
    }

    public function test_risposta_json_per_presenza_registrata_e_gia_presente(): void
    {
        [$riunione, $socio, $tessera] = $this->assembleaConAvente();

        $this->comeAdmin()
            ->postJson(route('riunioni.appello.codice', $riunione), ['codice' => $tessera->numero_tessera])
            ->assertOk()
            ->assertJson([
                'esito' => 'ok',
                'socio_id' => $socio->id,
                'messaggio' => 'Presenza registrata: '.$socio->fresh()->nome_completo.'.',
            ])
            ->assertJsonStructure(['esito', 'nome', 'socio_id', 'presente_dalle', 'messaggio', 'quorum']);

        $this->assertTrue(RiunionePartecipante::query()->where('socio_id', $socio->id)->firstOrFail()->isPresente());

        $risposta = $this->comeAdmin()
            ->postJson(route('riunioni.appello.codice', $riunione), ['codice' => route('tessere.verifica', $tessera->id)])
            ->assertOk()
            ->assertJson(['esito' => 'dup']);
        $this->assertStringContainsString('id="quorum"', (string) $risposta->json('quorum'));
        $this->assertStringContainsString('Quorum costitutivo', (string) $risposta->json('quorum'));
    }

    public function test_risposta_json_per_codice_sconosciuto_e_validazione(): void
    {
        [$riunione] = $this->assembleaConAvente();

        $this->comeAdmin()
            ->postJson(route('riunioni.appello.codice', $riunione), ['codice' => 'nessuno'])
            ->assertNotFound()
            ->assertJson(['esito' => 'err', 'messaggio' => 'Nessun avente diritto corrisponde al codice "nessuno".']);

        $this->comeAdmin()
            ->postJson(route('riunioni.appello.codice', $riunione), [])
            ->assertStatus(422)
            ->assertJson(['esito' => 'err']);
    }

    public function test_risposta_json_con_presenze_bloccate(): void
    {
        [$riunione, , $tessera] = $this->assembleaConAvente(['stato' => Riunione::STATO_ANNULLATA]);

        $this->comeAdmin()
            ->postJson(route('riunioni.appello.codice', $riunione), ['codice' => $tessera->numero_tessera])
            ->assertStatus(409)
            ->assertJson(['esito' => 'err']);
    }

    public function test_senza_json_resta_il_redirect_con_messaggio(): void
    {
        [$riunione, , $tessera] = $this->assembleaConAvente();

        $this->comeAdmin()
            ->post(route('riunioni.appello.codice', $riunione), ['codice' => $tessera->numero_tessera])
            ->assertRedirect(route('riunioni.appello', $riunione))
            ->assertSessionHas('success');

        $this->comeAdmin()
            ->post(route('riunioni.appello.codice', $riunione), [])
            ->assertSessionHasErrors('codice');
    }

    public function test_la_pagina_carica_il_modulo_del_lettore(): void
    {
        [$riunione, $socio] = $this->assembleaConAvente();

        $this->comeAdmin()->get(route('riunioni.appello', $riunione))
            ->assertOk()
            ->assertSee('assets/js/lettore-codici.js', false)
            ->assertSee('data-socio-id="'.$socio->id.'"', false);
    }
}

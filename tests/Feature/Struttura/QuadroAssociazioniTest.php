<?php

namespace Tests\Feature\Struttura;

use App\Models\Adempimento;
use App\Models\AdempimentoAnno;
use App\Models\Associazione;
use App\Models\EmailLog;
use App\Models\EmailQueue;
use App\Models\Quota;
use App\Models\Scadenza;
use App\Models\Socio;
use App\Models\TagAssociazione;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Struttura\QuadroAssociazioni;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Quadro delle associazioni: numeri giusti per ognuna, tag, accesso, nessun nome, CSV. */
class QuadroAssociazioniTest extends TestCase
{
    use RefreshDatabase;

    private Utente $super;

    private Associazione $alfa;

    private Associazione $beta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-05-10 09:00:00');
        $this->super = Utente::factory()->superAdmin()->create();
        $this->alfa = Associazione::factory()->create(['nome' => 'Alfa Volley']);
        $this->beta = Associazione::factory()->create(['nome' => 'Beta Teatro']);
        Associazione::factory()->create(['nome' => 'Chiusa', 'attiva' => false]);
        $this->actingAs($this->super);
    }

    /** @return array<string, int> */
    private function numeri(Associazione $associazione): array
    {
        return app(QuadroAssociazioni::class)->righe()->firstWhere(fn (array $r): bool => $r['associazione']->is($associazione))['numeri'];
    }

    private function socio(Associazione $associazione, string $stato = Socio::STATO_ATTIVO): Socio
    {
        return Socio::factory()->create(['associazione_id' => $associazione->id, 'nome' => 'Annamaria', 'cognome' => 'Riservati', 'stato' => $stato]);
    }

    public function test_ogni_associazione_ha_i_suoi_numeri(): void
    {
        $this->assertSame(array_keys(QuadroAssociazioni::VOCI), array_keys($this->numeri($this->alfa)));
        $this->assertSame(0, array_sum($this->numeri($this->alfa)));

        $socio = $this->socio($this->alfa);
        $this->socio($this->alfa, Socio::STATO_RADIATO);
        $this->socio($this->beta);
        $this->socio($this->beta)->delete();
        foreach (['2027-05-10', '2027-06-09', '2027-06-10', '2027-05-09'] as $giorno) {
            Scadenza::create(['associazione_id' => $this->alfa->id, 'titolo' => 'Rinnovo', 'tipo_scadenza' => 'Generale', 'data_scadenza' => $giorno, 'stato' => Scadenza::STATO_ATTIVA]);
        }
        Scadenza::create(['associazione_id' => $this->alfa->id, 'titolo' => 'Rinnovo', 'tipo_scadenza' => 'Generale', 'data_scadenza' => '2027-05-12', 'stato' => Scadenza::STATO_COMPLETATA]);
        foreach ([[2027, Tessera::STATO_ATTIVA], [2026, Tessera::STATO_SCADUTA], [2025, Tessera::STATO_ANNULLATA]] as [$anno, $stato]) {
            Tessera::factory()->create(['associazione_id' => $this->alfa->id, 'socio_id' => $socio->id, 'anno_validita' => $anno, 'stato' => $stato]);
        }
        Quota::factory()->create(['associazione_id' => $this->alfa->id, 'socio_id' => $socio->id, 'anno' => 2027, 'data_pagamento' => '2027-01-10']);
        Quota::factory()->count(2)->create(['associazione_id' => $this->alfa->id, 'socio_id' => $socio->id, 'anno' => 2027, 'data_pagamento' => null]);
        Quota::factory()->create(['associazione_id' => $this->alfa->id, 'socio_id' => $socio->id, 'anno' => 2026, 'data_pagamento' => null]);

        $numeri = $this->numeri($this->alfa);
        $this->assertSame([1, 2, 1, 1, 1, 2], [$numeri['soci'], $numeri['scadenze'], $numeri['scadute'], $numeri['tessere'], $numeri['pagate'], $numeri['non_pagate']]);
        $this->assertSame(1, $this->numeri($this->beta)['soci']);
        $this->assertSame(1, array_sum($this->numeri($this->beta)));
    }

    public function test_adempimenti_in_ritardo(): void
    {
        $crea = function (int $mese, string $creato, array $dati = []): Adempimento {
            $adempimento = Adempimento::factory()->create($dati + ['associazione_id' => $this->alfa->id, 'mese_scadenza' => $mese, 'attivo' => true]);
            $adempimento->forceFill(['created_at' => $creato])->saveQuietly();

            return $adempimento;
        };
        $crea(4, '2026-11-01');
        $crea(4, '2027-04-20');
        $this->assertSame(2, $this->numeri($this->alfa)['adempimenti']);

        // Questo mese non è ancora finito; scritto a maggio, aprile è dell'anno prossimo; spento
        $crea(5, '2026-11-01');
        $crea(4, '2027-05-02');
        $crea(3, '2026-11-01', ['attivo' => false]);
        $fatto = $crea(2, '2026-11-01');
        AdempimentoAnno::create(['associazione_id' => $this->alfa->id, 'adempimento_id' => $fatto->id, 'anno' => 2027, 'completato_at' => now()]);
        $this->assertSame(2, $this->numeri($this->alfa)['adempimenti']);
        // Fatto solo l'anno scorso non basta
        AdempimentoAnno::query()->update(['anno' => 2026]);
        $this->assertSame(3, $this->numeri($this->alfa)['adempimenti']);

        // In Italia è già il 1° maggio, e aprile è dell'anno prossimo; un'ora prima è ancora aprile
        $crea(4, '2027-04-30 22:30:00');
        $this->assertSame(3, $this->numeri($this->alfa)['adempimenti']);
        $crea(4, '2027-04-30 21:30:00');
        $this->assertSame(4, $this->numeri($this->alfa)['adempimenti']);
    }

    public function test_email_che_non_partono(): void
    {
        foreach ([[EmailLog::STATUS_FAILED, 1], [EmailLog::STATUS_FAILED, 31], [EmailLog::STATUS_SENT, 1]] as [$stato, $giorni]) {
            EmailLog::create(['associazione_id' => $this->alfa->id, 'to_email' => 'segreto@example.com', 'subject' => 'x', 'status' => $stato, 'sent_at' => now()->subDays($giorni)]);
        }
        foreach ([[EmailQueue::STATUS_PENDING, -25, null], [EmailQueue::STATUS_PENDING, -23, null], [EmailQueue::STATUS_PENDING, -50, 5], [EmailQueue::STATUS_SENT, -50, null]] as [$stato, $creata, $riprova]) {
            $riga = EmailQueue::create(['associazione_id' => $this->alfa->id, 'batch_id' => (string) Str::uuid(), 'to_email' => 'segreto@example.com', 'subject' => 'x', 'body_html' => 'x', 'status' => $stato]);
            $riga->forceFill(['created_at' => now()->addHours($creata), 'next_attempt_at' => $riprova === null ? null : now()->addHours($riprova)])->saveQuietly();
        }
        $numeri = $this->numeri($this->alfa);
        $this->assertSame([1, 1], [$numeri['email'], $numeri['ferme']]);
    }

    public function test_pagina_filtro_per_tag_e_nessun_nome(): void
    {
        $this->socio($this->alfa);
        $tag = TagAssociazione::query()->create(['nome' => 'Sportive']);
        $tag->associazioni()->sync([$this->alfa->id]);
        $this->get(route('associazioni.index'))->assertSee(route('associazioni.quadro'), false);
        $this->get(route('associazioni.quadro'))->assertOk()->assertSee('Alfa Volley')->assertSee('Beta Teatro')->assertDontSee('Chiusa')->assertDontSee('Riservati');
        // Con un'associazione già scelta il quadro resta quello di tutte
        $this->withSession(['associazione_id' => $this->beta->id])->get(route('associazioni.quadro'))->assertSee('Alfa Volley, Soci attivi: 1');
        $this->get(route('associazioni.quadro', ['tag' => $tag->id]))->assertSee('Alfa Volley, Soci')->assertDontSee('Beta Teatro, Soci');
        $this->get(route('associazioni.quadro', ['tag' => (string) Str::uuid()]))->assertNotFound();
        $tag->associazioni()->sync([]);
        $this->get(route('associazioni.quadro', ['tag' => $tag->id]))->assertOk()->assertSee('Nessuna associazione attiva con questo tag');
    }

    public function test_csv(): void
    {
        $this->socio($this->alfa);
        $this->beta->update(['nome' => '=Beta']);
        $csv = $this->get(route('associazioni.quadro.csv'))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->streamedContent();
        $righe = array_map(fn (string $r): array => str_getcsv($r, ';'), explode("\n", trim(substr($csv, 3))));
        $this->assertCount(3, $righe);
        $this->assertCount(count(QuadroAssociazioni::VOCI) + 1, $righe[0]);
        $this->assertSame(['Associazione', 'Soci attivi'], array_slice($righe[0], 0, 2));
        $this->assertContains(['Alfa Volley', '1'], array_map(fn (array $r): array => array_slice($r, 0, 2), $righe));
        $this->assertContains("'=Beta", array_column($righe, 0));
        $this->assertStringNotContainsString('Riservati', $csv);
    }

    public function test_dal_numero_si_entra_nell_associazione(): void
    {
        foreach (QuadroAssociazioni::VOCI as $voce => [, $rotta]) {
            $this->assertTrue(app('router')->has($rotta), $rotta);
            $this->post(route('tenant.switch'), ['associazione_id' => $this->alfa->id, 'verso' => $voce])->assertRedirect(route($rotta))->assertSessionHas('associazione_id', $this->alfa->id);
        }
        $this->post(route('tenant.switch'), ['associazione_id' => $this->alfa->id])->assertRedirect(route('dashboard'));
        $this->post(route('tenant.switch'), ['associazione_id' => $this->alfa->id, 'verso' => 'https://example.com'])->assertSessionHasErrors('verso');
    }

    public function test_solo_super_admin(): void
    {
        foreach ([Utente::factory()->adminAssociazione(), Utente::factory()->operatore()] as $fabbrica) {
            $utente = $fabbrica->create(['associazione_id' => $this->alfa->id]);
            $this->app['auth']->forgetGuards();
            $this->actingAs($utente)->withSession(['associazione_id' => $this->alfa->id]);
            $this->get(route('associazioni.quadro'))->assertForbidden();
            $this->get(route('associazioni.quadro.csv'))->assertForbidden();
            $this->post(route('tenant.switch'), ['associazione_id' => $this->beta->id, 'verso' => 'soci'])->assertForbidden();
        }
        $this->app['auth']->forgetGuards();
        $this->get(route('associazioni.quadro'))->assertRedirect(route('login'));
    }
}

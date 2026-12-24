<?php

namespace Tests\Feature\Iscrizioni;

use App\Models\Associazione;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\Utente;
use App\Notifications\Iscrizioni\AvvisoIscrizioneNotification;
use App\Notifications\Iscrizioni\IscrizioneRifiutataNotification;
use App\Services\Iscrizioni\RicorsoIscrizioneService;
use App\Settings\IscrizioniSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Termini per decidere su una domanda di iscrizione e ricorso contro il
 * rifiuto: promemoria, link pubblico, ordine del giorno, esito.
 */
class TerminiAmmissioneTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
    }

    private function domanda(array $dati = []): RichiestaIscrizione
    {
        return RichiestaIscrizione::factory()->conSocio()->create($dati + ['associazione_id' => $this->associazione->id]);
    }

    private function rifiuta(RichiestaIscrizione $domanda): RichiestaIscrizione
    {
        $this->actingAs($this->admin)->post(route('richieste-iscrizione.rifiuta', $domanda), ['motivo' => 'Dati incompleti']);

        return $domanda->fresh();
    }

    public function test_termine_per_decidere_in_lista_scadenzario_e_promemoria_una_volta_sola(): void
    {
        $domanda = $this->domanda(['created_at' => now()->subDays(52)]);
        $this->domanda(['created_at' => now()->subDays(5)]);
        $this->domanda(['created_at' => now()->subYear()]);

        $this->artisan('iscrizioni:promemoria')->assertSuccessful();
        $this->artisan('iscrizioni:promemoria')->assertSuccessful();
        Notification::assertSentToTimes($this->admin, AvvisoIscrizioneNotification::class, 1);
        Notification::assertSentTo($this->admin, AvvisoIscrizioneNotification::class, fn ($n) => $n->richiesta->is($domanda));

        $this->actingAs($this->admin)->get(route('richieste-iscrizione.index'))->assertOk()
            ->assertSee('Mancano 8 giorni')->assertSee('Termine passato il');
        $this->get(route('scadenzario.index'))->assertOk()->assertSee('Domanda di iscrizione da decidere');

        IscrizioniSettings::per($this->associazione)->aggiorna(['giorni_decisione' => 0]);
        $this->get(route('richieste-iscrizione.index'))->assertOk()->assertDontSee('Mancano 8 giorni');
    }

    public function test_senza_impostazione_il_rifiuto_non_apre_il_ricorso(): void
    {
        $domanda = $this->rifiuta($this->domanda());

        $this->assertTrue($domanda->isRifiutata());
        $this->assertNull($domanda->linkRicorso());
        $this->assertFalse($domanda->ricorsoAperto());
    }

    public function test_ricorso_dal_link_all_ordine_del_giorno_e_all_esito(): void
    {
        IscrizioniSettings::per($this->associazione)->aggiorna(['ricorso_giorni' => 60]);
        $domanda = $this->rifiuta($this->domanda());
        $link = (string) $domanda->linkRicorso();

        Notification::assertSentTo($domanda->account, IscrizioneRifiutataNotification::class,
            fn ($n) => str_contains((string) $n->toMail($domanda->account)->actionUrl, '/ricorso-iscrizione/'));

        auth()->logout();
        $this->get('/ricorso-iscrizione/'.$domanda->id)->assertForbidden();
        $this->get($link)->assertOk()->assertSee('Dati incompleti');
        $azione = (string) $domanda->linkRicorso('iscrizione.ricorso.invia');
        $this->post($azione, ['motivi' => 'Ho allegato i dati mancanti'])->assertRedirect();
        $this->post($azione, ['motivi' => 'Di nuovo'])->assertSessionHasErrors('motivi');
        $this->get($link)->assertOk()->assertSee('Ricorso inviato');
        $this->assertSame('Ho allegato i dati mancanti', $domanda->fresh()->ricorso_motivi);
        Notification::assertSentTo($this->admin, AvvisoIscrizioneNotification::class, fn ($n) => $n->tipo === 'ricorso_iscrizione_ricevuto');

        $crea = fn (string $organo, ?string $associazione = null) => Riunione::factory()->create(['associazione_id' => $associazione ?? $this->associazione->id, 'organo' => $organo, 'stato' => Riunione::STATO_PIANIFICATA, 'odg' => []]);
        $organo = (string) array_key_first(Riunione::QUORUM_PREDEFINITI);
        $assemblea = $crea($organo);
        $this->actingAs($this->admin)->get(route('richieste-iscrizione.index'))->assertOk()->assertSee('Ho allegato i dati mancanti');

        $altra = Associazione::factory()->create();
        $this->post(route('richieste-iscrizione.ricorso.odg', $domanda), ['riunione_id' => $crea($organo, $altra->id)->id])->assertNotFound();
        $this->post(route('richieste-iscrizione.ricorso.odg', $domanda), ['riunione_id' => $assemblea->id])->assertSessionHasNoErrors();
        $this->post(route('richieste-iscrizione.ricorso.odg', $domanda), ['riunione_id' => $assemblea->id])->assertSessionHasNoErrors();
        $odg = $assemblea->fresh()->odg;
        $this->assertCount(1, $odg);
        $this->assertSame(RicorsoIscrizioneService::PUNTO_ODG, $odg[0]['punto']);
        $this->assertStringNotContainsString($domanda->account->cognome, json_encode($odg));

        $this->post(route('richieste-iscrizione.ricorso.esito', $domanda), ['esito' => 'accolto', 'data' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->post(route('richieste-iscrizione.ricorso.esito', $domanda), ['esito' => 'respinto', 'data' => now()->toDateString()])->assertSessionHasErrors('ricorso');
        $this->assertSame('accolto', $domanda->fresh()->ricorso_esito);
        Notification::assertSentTo($domanda->account, AvvisoIscrizioneNotification::class, fn ($n) => $n->tipo === 'ricorso_iscrizione_deciso');
    }

    public function test_termine_passato_e_domanda_di_un_altra_associazione(): void
    {
        IscrizioniSettings::per($this->associazione)->aggiorna(['ricorso_giorni' => 10]);
        $domanda = $this->rifiuta($this->domanda());
        $azione = (string) $domanda->linkRicorso('iscrizione.ricorso.invia');
        $this->travel(12)->days();
        $this->post($azione)->assertForbidden();
        $this->travelBack();

        $domanda->forceFill(['ricorso_chiesto_il' => now()])->save();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->actingAs($estraneo)->withSession(['associazione_id' => $estraneo->associazione_id])
            ->post(route('richieste-iscrizione.ricorso.esito', $domanda), ['esito' => 'accolto', 'data' => now()->toDateString()])->assertNotFound();
        $this->assertNull($domanda->fresh()->ricorso_esito);
    }

    public function test_la_cancellazione_dell_account_svuota_domanda_e_ricorso(): void
    {
        IscrizioniSettings::per($this->associazione)->aggiorna(['ricorso_giorni' => 60]);
        $domanda = $this->rifiuta($this->domanda());
        $link = (string) $domanda->linkRicorso();
        $domanda->forceFill(['ricorso_chiesto_il' => now(), 'ricorso_motivi' => 'Motivi personali'])->save();

        $domanda->account->anonimizza();

        $domanda->refresh();
        $this->assertSame([], $domanda->dati_form);
        $this->assertNull($domanda->ricorso_motivi);
        $this->assertFalse($domanda->ricorsoDaDecidere());
        $this->get($link)->assertNotFound();
    }
}

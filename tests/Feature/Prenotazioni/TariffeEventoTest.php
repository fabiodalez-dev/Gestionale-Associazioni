<?php

namespace Tests\Feature\Prenotazioni;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\TariffaEvento;
use App\Models\Tutela;
use App\Models\Utente;
use App\Services\EventiVita\SerieEventiService;
use App\Services\FrontendPubblico\DatiStrutturati;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Tariffe ed extra di un evento: totale, massimi, tariffa dei soci, minori,
 * serie, prezzi fermi e isolamento.
 */
class TariffeEventoTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Evento $evento;

    private Account $account;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->evento = Evento::factory()->pubblicato()->conCapienza(10)->create(['associazione_id' => $this->associazione->id, 'data_evento' => now()->addWeek(), 'max_posti_per_prenotazione' => 4, 'prezzo' => 50]);
        $this->account = $this->account();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function account(): Account
    {
        return Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $dati */
    private function tariffa(string $nome, float $prezzo, array $dati = []): TariffaEvento
    {
        return $this->evento->tariffe()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => $nome, 'prezzo' => $prezzo]);
    }

    /** @param array<string, int> $tariffe */
    private function prenota(array $tariffe, ?Account $account = null, array $altro = []): TestResponse
    {
        return $this->actingAs($account ?? $this->account, 'account')->post("/a/{$this->associazione->slug}/eventi/{$this->evento->id}/prenota", $altro + ['tariffe' => $tariffe]);
    }

    public function test_due_adulti_un_bambino_e_due_pranzi(): void
    {
        $adulto = $this->tariffa('Adulto', 20.5);
        $bambino = $this->tariffa('Bambino', 0);
        $pranzo = $this->tariffa('Pranzo', 12, ['extra' => true]);
        $this->assertSame('20.50', $this->evento->fresh()->prezzo);

        $this->actingAs($this->account, 'account')->get("/a/{$this->associazione->slug}/eventi/{$this->evento->id}")
            ->assertOk()->assertSee('Adulto')->assertSee('Extra facoltativi')->assertDontSee('Numero di posti');
        $this->prenota([$adulto->id => 2, $bambino->id => 1, $pranzo->id => 4])->assertSessionHasErrors('posti');
        $this->prenota([$pranzo->id => 1])->assertSessionHasErrors('posti');
        $this->prenota([$adulto->id => 4, $bambino->id => 1])->assertSessionHasErrors('posti');
        // I posti scritti a parte non contano: valgono le tariffe
        $this->prenota([$adulto->id => 2, $bambino->id => 1, $pranzo->id => 2], altro: ['posti' => 1])->assertSessionHasNoErrors();

        $prenotazione = Prenotazione::allTenants()->sole();
        $this->assertSame([3, '65.00', Prenotazione::STATO_IN_ATTESA_PAGAMENTO], [$prenotazione->posti, $prenotazione->importo_totale, $prenotazione->stato]);
        $this->assertSame(['Adulto' => 2, 'Bambino' => 1, 'Pranzo' => 2], $prenotazione->righe()->withoutGlobalScopes()->pluck('quantita', 'nome')->all());
        $this->get("/a/{$this->associazione->slug}/prenotazioni/{$prenotazione->id}/esito")->assertOk()->assertSee('Pranzo');

        // Il prezzo cambia dopo: la prenotazione tiene il suo
        $adulto->update(['prezzo' => 30]);
        $bambino->delete();
        $this->assertSame(['20.50', '0.00', '12.00'], $prenotazione->righe()->withoutGlobalScopes()->pluck('prezzo')->all());
        $this->assertSame('65.00', $prenotazione->fresh()->importo_totale);
    }

    public function test_solo_posti_gratuiti_si_conferma_subito_e_gli_extra_si_pagano(): void
    {
        $this->evento->update(['prezzo' => 0]);
        $bus = $this->tariffa('Bus', 5, ['extra' => true]);
        $this->prenota([$bus->id => 1], altro: ['posti' => 2])->assertSessionHasNoErrors();
        $prenotazione = Prenotazione::allTenants()->sole();
        $this->assertSame([2, '5.00', Prenotazione::STATO_IN_ATTESA_PAGAMENTO], [$prenotazione->posti, $prenotazione->importo_totale, $prenotazione->stato]);
        $this->prenota([$bus->id => 0], $this->account(), ['posti' => 1])->assertSessionHasNoErrors();
        $this->assertSame(1, Prenotazione::allTenants()->where('stato', Prenotazione::STATO_CONFERMATA)->count());
    }

    public function test_massimo_per_tariffa_conta_anche_la_lista_d_attesa(): void
    {
        $this->evento->update(['capienza' => 1, 'lista_attesa_attiva' => true]);
        $ridotta = $this->tariffa('Ridotta', 5, ['quantita_massima' => 2]);
        $this->prenota([$ridotta->id => 1])->assertSessionHasNoErrors();
        $inCoda = $this->account();
        $this->prenota([$ridotta->id => 1], $inCoda)->assertSessionHasNoErrors();
        $this->assertSame(Prenotazione::STATO_LISTA_ATTESA, Prenotazione::allTenants()->where('account_id', $inCoda->id)->sole()->stato);
        $this->prenota([$ridotta->id => 1], $this->account())->assertSessionHasErrors('posti');
        $this->get("/a/{$this->associazione->slug}/eventi/{$this->evento->id}")->assertOk()->assertSee(', esaurito');
        // Un posto annullato torna disponibile
        Prenotazione::allTenants()->where('account_id', $inCoda->id)->update(['stato' => Prenotazione::STATO_ANNULLATA]);
        $this->prenota([$ridotta->id => 1], $this->account())->assertSessionHasNoErrors();
    }

    public function test_tariffa_dei_soci_e_prenotazione_del_tutore(): void
    {
        $soci = $this->tariffa('Socio', 8, ['riservata_soci' => true]);
        $this->tariffa('Ospite', 15);
        $this->prenota([$soci->id => 1])->assertSessionHasErrors('posti');

        $minore = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => now()->subYears(9)]);
        $tutela = Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $this->account->id, 'socio_id' => $minore->id, 'valida_dal' => OraItaliana::giorno()->subDay(), 'verificata_at' => now()]);
        $url = route('pubblico.account.tutele.prenota', [$this->associazione->slug, $tutela, $this->evento]);
        $this->get(route('pubblico.account.tutele.prenotazioni', [$this->associazione->slug, $tutela]))->assertOk()->assertSee('Ospite');
        $this->post($url, ['posti' => 1, 'tariffe' => [$soci->id => 2]])->assertSessionHasErrors('evento');
        $this->post($url, ['posti' => 1, 'tariffe' => [$soci->id => 1]])->assertSessionHasNoErrors();
        $this->assertSame('8.00', Prenotazione::allTenants()->sole()->importo_totale);
    }

    public function test_gestione_serie_e_isolamento(): void
    {
        $sessione = ['associazione_id' => $this->associazione->id];
        $serie = (string) str()->uuid();
        $this->evento->forceFill(['serie_id' => $serie])->save();
        $altraData = Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id, 'data_evento' => now()->addWeeks(2), 'serie_id' => $serie, 'prezzo' => 50]);
        $this->actingAs($this->admin)->withSession($sessione);
        $this->post(route('eventi.tariffe.store', $this->evento), ['nome' => 'Adulto', 'prezzo' => 18])->assertSessionHasNoErrors();
        $this->post(route('eventi.tariffe.store', $this->evento), ['nome' => 'Pranzo', 'prezzo' => 10, 'extra' => 1])->assertSessionHasNoErrors();
        $this->get(route('eventi.tariffe.index', $this->evento))->assertOk()->assertSee('Pranzo');
        $this->post(route('eventi.tariffe.copia', $this->evento));
        $this->post(route('eventi.tariffe.copia', $this->evento));
        $this->assertSame([2, '18.00'], [$altraData->tariffe()->count(), $altraData->fresh()->prezzo]);

        // Il prezzo scritto nel modulo dell'evento non batte le tariffe
        $this->evento->fresh()->update(['prezzo' => 99]);
        $this->assertSame('18.00', $this->evento->fresh()->prezzo);

        $this->get(route('eventi.serie.show', $this->evento))->assertOk()->assertSee('il prezzo non cambia da qui');
        $this->evento->tariffe()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Sostenitore', 'prezzo' => 40]);
        $offerta = app(DatiStrutturati::class)->evento($this->evento->fresh(), $this->associazione)['offers'];
        $this->assertSame(['AggregateOffer', '18.00', '40.00'], [$offerta['@type'], $offerta['lowPrice'], $offerta['highPrice']]);
        $this->evento->tariffe()->where('nome', 'Sostenitore')->sole()->delete();

        // Né passa alle date senza tariffe; tolte le tariffe torna il prezzo unico
        $altraData->tariffe()->get()->each->delete();
        $this->assertSame('50.00', $altraData->fresh()->prezzo);
        app(SerieEventiService::class)->aggiornaSerie($this->evento->fresh(), ['prezzo' => 18, 'luogo' => 'Sala grande']);
        $this->assertSame(['50.00', 'Sala grande'], [$altraData->fresh()->prezzo, $altraData->fresh()->luogo]);
        $adulto = $this->evento->tariffe()->where('nome', 'Adulto')->sole();
        $adulto->update(['attiva' => false]);
        $this->assertSame('99.00', $this->evento->fresh()->prezzo);
        $adulto->update(['attiva' => true]);
        $this->post(route('eventi.tariffe.copia', $this->evento));

        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->assignRole('admin_associazione');
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id]);
        $this->post(route('eventi.tariffe.store', $this->evento), ['nome' => 'X', 'prezzo' => 1])->assertNotFound();

        // La tariffa di un altro evento non vale per questo
        $daAltroEvento = $altraData->tariffe()->withoutGlobalScopes()->where('nome', 'Adulto')->sole();
        $this->prenota([$daAltroEvento->id => 1])->assertSessionHasErrors('posti');
    }
}

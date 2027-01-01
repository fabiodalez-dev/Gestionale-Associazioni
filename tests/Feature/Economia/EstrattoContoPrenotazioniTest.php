<?php

namespace Tests\Feature\Economia;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\EstrattoContoRiga;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Economia\EstrattoContoService;
use App\Services\Integrita\IntegritaService;
use App\Services\Pagamenti\RicevutaService;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Issue #61, seconda parte: prenotazioni a pagamento degli eventi
 * nell'estratto conto, ricevute delle prenotazioni e pagina dell'area soci.
 */
class EstrattoContoPrenotazioniTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    private Account $account;

    private Evento $evento;

    private EstrattoContoService $servizio;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $this->socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        $this->account = Account::factory()->collegatoASocio($this->socio)->create(['associazione_id' => $this->associazione->id]);
        $this->evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Cena sociale', 'capienza' => 50]);
        $this->servizio = app(EstrattoContoService::class);
    }

    private function prenotazione(array $attributi = [], ?Account $account = null): Prenotazione
    {
        return Prenotazione::factory()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $this->evento->id,
            'account_id' => ($account ?? $this->account)->id,
            'stato' => Prenotazione::STATO_IN_ATTESA_PAGAMENTO,
            'posti' => 2,
            'prezzo_unitario' => 12.5,
            'importo_totale' => 25,
            'scadenza_pagamento_at' => now()->addMinutes(30),
        ], $attributi));
    }

    private function paga(Prenotazione $prenotazione): void
    {
        app(PrenotazioneService::class)->onPagamentoCompletato($prenotazione->id, $this->associazione->id, 'offline', 'manuale-1');
    }

    public function test_saldo_coerente_con_quote_ed_eventi_non_pagati(): void
    {
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'importo' => 40, 'anno' => 2026]);
        $daPagare = $this->prenotazione();
        $pagata = $this->prenotazione(['importo_totale' => 10, 'posti' => 1]);
        $this->paga($pagata);
        // Gratuita e in lista d'attesa: niente addebito
        $this->prenotazione(['importo_totale' => 0, 'stato' => Prenotazione::STATO_CONFERMATA]);
        $this->prenotazione(['stato' => Prenotazione::STATO_LISTA_ATTESA]);

        $quoteNonPagate = (float) Quota::allTenants()->where('socio_id', $this->socio->id)->whereNull('data_pagamento')->sum('importo');
        $eventiNonPagati = (float) Prenotazione::allTenants()->where('account_id', $this->account->id)
            ->whereIn('stato', EstrattoContoService::STATI_PRENOTAZIONE_DOVUTA)->whereNull('pagata_at')->sum('importo_totale');

        $this->assertSame(65.0, $quoteNonPagate + $eventiNonPagati);
        $this->assertSame(round($quoteNonPagate + $eventiNonPagati, 2), $this->servizio->saldo($this->socio));

        $riga = EstrattoContoRiga::query()->withoutGlobalScopes()->where('origine_id', $daPagare->id)->sole();
        $this->assertStringContainsString('«Cena sociale»', $riga->descrizione);
        $this->assertSame('offline', EstrattoContoRiga::query()->withoutGlobalScopes()->where('origine_id', $pagata->id)->where('tipo', 'pagamento')->value('metodo'));
    }

    public function test_scaduta_e_pagata_poi_annullata_si_stornano_senza_cancellare(): void
    {
        $scaduta = $this->prenotazione();
        $scaduta->forceFill(['stato' => Prenotazione::STATO_SCADUTA])->save();
        $this->assertSame(0.0, $this->servizio->saldo($this->socio));

        $pagata = $this->prenotazione();
        $this->paga($pagata);
        $this->assertSame(0.0, $this->servizio->saldo($this->socio));

        // Annullata dopo il pagamento: il socio resta a credito finché il rimborso non viene stornato
        app(PrenotazioneService::class)->annulla($pagata->fresh(), $this->admin, 'Annullata dall\'organizzazione');
        $this->assertSame(-25.0, $this->servizio->saldo($this->socio));

        $pagamento = EstrattoContoRiga::query()->withoutGlobalScopes()->where('origine_id', $pagata->id)->where('tipo', 'pagamento')->sole();
        $this->servizio->storna($pagamento, 'Rimborso con bonifico', $this->admin);
        $this->assertSame(0.0, $this->servizio->saldo($this->socio));

        // Il rimborso resta anche dopo una nuova sincronizzazione (account
        // scollegato e ricollegato, riallineamento delle prenotazioni)
        $this->servizio->sincronizzaPrenotazione($pagata->fresh());
        $this->account->forceFill(['socio_id' => null])->save();
        $this->account->forceFill(['socio_id' => $this->socio->id])->save();
        $this->servizio->sincronizzaPrenotazioniAccount($this->account->id);
        $this->assertSame(0.0, $this->servizio->saldo($this->socio));

        // Addebito, storno (scaduta); addebito, pagamento, storno addebito, storno pagamento
        $this->assertSame(6, EstrattoContoRiga::query()->withoutGlobalScopes()->count());
        $this->assertSame(3, EstrattoContoRiga::query()->withoutGlobalScopes()->where('tipo', 'storno')->count());
    }

    public function test_conta_solo_l_account_collegato_al_socio(): void
    {
        $anonimo = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->travelTo(now()->subDays(15));
        $this->prenotazione([], $anonimo);
        $prenotata = OraItaliana::oggi()->toDateString();
        $this->travelBack();
        $this->assertSame(0, EstrattoContoRiga::query()->withoutGlobalScopes()->count());

        // Collegato in seguito: le prenotazioni passano all'estratto conto
        $altro = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $anonimo->forceFill(['socio_id' => $altro->id])->save();
        $this->assertSame(25.0, $this->servizio->saldo($altro));
        // L'addebito porta la data della prenotazione, non quella del collegamento
        $this->assertSame($prenotata, EstrattoContoRiga::query()->withoutGlobalScopes()->where('tipo', 'addebito')->sole()->data->toDateString());

        // Scollegato: l'addebito si storna
        $anonimo->forceFill(['socio_id' => null])->save();
        $this->assertSame(0.0, $this->servizio->saldo($altro));
    }

    public function test_ricevuta_della_prenotazione_nella_serie_delle_quote(): void
    {
        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'importo' => 40, 'anno' => (int) OraItaliana::oggi()->year]);
        $quota->forceFill(['data_pagamento' => OraItaliana::oggi()->toDateString(), 'metodo_pagamento' => 'contanti'])->save();
        $ricevute = app(RicevutaService::class);
        $this->assertSame(1, $ricevute->emettiPerQuota($quota->fresh())->numero);

        $prenotazione = $this->prenotazione();
        $this->assertNull($ricevute->emettiPerPrenotazione($prenotazione));
        $this->paga($prenotazione);

        $ricevuta = $ricevute->emettiPerPrenotazione($prenotazione->fresh());
        $this->assertSame(2, $ricevuta->numero);
        $this->assertNull($ricevuta->quota_id);
        $this->assertSame($this->socio->cognome, $ricevuta->intestatario_cognome);
        $this->assertStringContainsString('Cena sociale', (string) $ricevuta->tipo_quota);
        // Idempotente
        $this->assertSame($ricevuta->id, $ricevute->emettiPerPrenotazione($prenotazione->fresh())->id);
        $this->assertSame(2, Ricevuta::allTenants()->count());

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('prenotazioni.ricevuta', $prenotazione->id))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $altraAssociazione = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altraAssociazione->id]);
        $estraneo->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altraAssociazione->id])
            ->get(route('prenotazioni.ricevuta', $prenotazione->id))
            ->assertNotFound();
    }

    public function test_ricevuta_della_prenotazione_richiede_il_permesso_sulle_quote(): void
    {
        $prenotazione = $this->prenotazione();
        $this->paga($prenotazione);

        // Vede gli eventi ma non le quote: niente ricevuta e nessun numero consumato
        $soloEventi = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $soloEventi->givePermissionTo('eventi.view');
        $this->assertFalse($soloEventi->can('quote.view'));

        $this->actingAs($soloEventi)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('prenotazioni.ricevuta', $prenotazione->id))
            ->assertForbidden();
        $this->assertSame(0, Ricevuta::allTenants()->count());

        $this->actingAs($soloEventi)
            ->get(route('eventi.prenotazioni.index', $this->evento))
            ->assertOk()
            ->assertDontSee(route('prenotazioni.ricevuta', $prenotazione->id), false);
    }

    public function test_ricevuta_della_prenotazione_di_un_evento_di_un_altra_sede(): void
    {
        $milano = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Milano']);
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $this->evento->forceFill(['sede_id' => $milano->id])->save();
        $prenotazione = $this->prenotazione();
        $this->paga($prenotazione);

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->givePermissionTo(['eventi.view', 'quote.view']);
        $operatore->assegnaSedi([$padova->id]);

        $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('prenotazioni.ricevuta', $prenotazione->id))
            ->assertNotFound();
        $this->assertSame(0, Ricevuta::allTenants()->count());

        // Nella sede dell'evento la ricevuta si scarica
        $operatore->assegnaSedi([$milano->id]);
        $this->actingAs($operatore->fresh())
            ->get(route('prenotazioni.ricevuta', $prenotazione->id))
            ->assertOk();
    }

    public function test_pagina_dell_area_soci_con_ricevute_ed_export(): void
    {
        $prenotazione = $this->prenotazione();
        $this->paga($prenotazione);
        $this->prenotazione(['importo_totale' => 30, 'posti' => 1]);

        $this->actingAs($this->socio, 'socio')
            ->get(route('area-soci.estratto-conto'))
            ->assertOk()
            ->assertSee('data-saldo="30.00"', false)
            ->assertSee(route('area-soci.prenotazioni.ricevuta', $prenotazione->id), false);

        $this->actingAs($this->socio, 'socio')
            ->get(route('area-soci.prenotazioni.ricevuta', $prenotazione->id))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $csv = $this->actingAs($this->socio, 'socio')->get(route('area-soci.estratto-conto.export'));
        $csv->assertOk();
        $this->assertStringContainsString('Cena sociale', $csv->streamedContent());

        // La prenotazione di un altro socio non si scarica
        $altroSocio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($altroSocio, 'socio')
            ->get(route('area-soci.prenotazioni.ricevuta', $prenotazione->id))
            ->assertNotFound();
        $this->actingAs($altroSocio, 'socio')
            ->get(route('area-soci.estratto-conto'))
            ->assertOk()
            ->assertSee('data-saldo="0.00"', false);
    }

    public function test_ricevuta_dall_area_account(): void
    {
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $this->account->forceFill(['email_verified_at' => now()])->save();
        $prenotazione = $this->prenotazione();
        $this->paga($prenotazione);

        $this->actingAs($this->account, 'account')
            ->get(route('pubblico.account.prenotazioni.ricevuta', ['associazione' => $this->associazione->slug, 'prenotazione' => $prenotazione->id]))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $altro = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($altro, 'account')
            ->get(route('pubblico.account.prenotazioni.ricevuta', ['associazione' => $this->associazione->slug, 'prenotazione' => $prenotazione->id]))
            ->assertNotFound();
    }

    public function test_ricevuta_dell_area_soci_solo_al_socio_intestatario(): void
    {
        $prenotazione = $this->prenotazione();
        $this->paga($prenotazione);
        $this->actingAs($this->socio, 'socio')
            ->get(route('area-soci.prenotazioni.ricevuta', $prenotazione->id))
            ->assertOk();
        $ricevuta = Ricevuta::allTenants()->where('prenotazione_id', $prenotazione->id)->sole();
        $this->assertSame($this->socio->id, $ricevuta->socio_id);

        // L'account passa a un altro socio: la ricevuta già emessa porta nome e
        // codice fiscale del primo e non si serve al nuovo titolare
        $nuovo = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        $this->account->forceFill(['socio_id' => $nuovo->id])->save();

        $this->actingAs($nuovo, 'socio')
            ->get(route('area-soci.prenotazioni.ricevuta', $prenotazione->id))
            ->assertNotFound();
        $this->actingAs($this->socio, 'socio')
            ->get(route('area-soci.prenotazioni.ricevuta', $prenotazione->id))
            ->assertNotFound();
        $this->assertSame(1, Ricevuta::allTenants()->count());
    }

    public function test_ricevuta_dell_area_account_non_espone_il_socio_scollegato(): void
    {
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $this->account->forceFill(['email_verified_at' => now()])->save();
        $url = fn (Prenotazione $p) => route('pubblico.account.prenotazioni.ricevuta', ['associazione' => $this->associazione->slug, 'prenotazione' => $p->id]);

        $prenotazione = $this->prenotazione();
        $this->paga($prenotazione);
        $this->actingAs($this->account, 'account')->get($url($prenotazione))->assertOk();

        // Account scollegato dal socio: la ricevuta con i dati del socio non si scarica più
        $this->account->forceFill(['socio_id' => null])->save();
        $this->actingAs($this->account->fresh(), 'account')->get($url($prenotazione))->assertNotFound();

        // Collegato a un altro socio: nemmeno
        $altro = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->account->forceFill(['socio_id' => $altro->id])->save();
        $this->actingAs($this->account->fresh(), 'account')->get($url($prenotazione))->assertNotFound();

        // Una ricevuta emessa senza socio (intestata all'account) resta scaricabile
        $this->account->forceFill(['socio_id' => null])->save();
        $senzaSocio = $this->prenotazione(['importo_totale' => 10, 'posti' => 1]);
        $this->paga($senzaSocio);
        $this->actingAs($this->account->fresh(), 'account')->get($url($senzaSocio))->assertOk();
        $this->assertNull(Ricevuta::allTenants()->where('prenotazione_id', $senzaSocio->id)->value('socio_id'));
    }

    public function test_unione_dei_duplicati_sposta_l_intestatario_delle_ricevute(): void
    {
        $prenotazione = $this->prenotazione();
        $this->paga($prenotazione);
        $ricevuta = app(RicevutaService::class)->emettiPerPrenotazione($prenotazione->fresh());

        $principale = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        app(MergeSociService::class)->merge($principale, $this->socio, $this->admin);

        $this->assertSame($principale->id, $ricevuta->fresh()->socio_id);
        $this->actingAs($principale, 'socio')
            ->get(route('area-soci.prenotazioni.ricevuta', $prenotazione->id))
            ->assertOk();
    }

    public function test_riparazione_di_integrita_storna_l_addebito(): void
    {
        $prenotazione = $this->prenotazione();
        $this->assertSame(25.0, $this->servizio->saldo($this->socio));

        // Evento nel cestino senza passare da eliminaEvento: prenotazione rimasta attiva
        $this->evento->delete();
        app(IntegritaService::class)->ripara('prenotazioni-evento-eliminato', $this->associazione->id);

        $this->assertSame(Prenotazione::STATO_ANNULLATA, $prenotazione->fresh()->stato);
        $this->assertSame(0.0, $this->servizio->saldo($this->socio));
    }
}

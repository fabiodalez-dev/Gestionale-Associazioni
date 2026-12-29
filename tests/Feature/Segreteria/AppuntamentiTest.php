<?php

namespace Tests\Feature\Segreteria;

use App\Models\Account;
use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Models\Chiusura;
use App\Models\FasciaAppuntamento;
use App\Models\RegolaConservazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Segreteria\AppuntamentoNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\EventiVita\CalendarioPersonaleService;
use App\Services\EventiVita\VoceCalendario;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\Conservazione;
use App\Services\Privacy\DatiPersonali;
use App\Services\Segreteria\AppuntamentiSegreteria;
use App\Settings\AppuntamentiSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Appuntamenti con la segreteria: posti liberi, doppia prenotazione, chiusure, disdetta, promemoria, sedi. */
class AppuntamentiTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    private FasciaAppuntamento $martedi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        // Lunedì, le 10 in Italia
        $this->travelTo('2027-03-01 09:00:00');
        Notification::fake();
        $this->associazione = Associazione::factory()->create(['slug' => 'circolo', 'nome' => 'Circolo', 'frontend_pubblico_attivo' => true]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->syncRoles(['admin_associazione']);
        $this->socio = $this->socio('Anna');
        $this->martedi = $this->fascia(2, '09:00', '10:00');
        $this->imposta();
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $dati */
    private function imposta(array $dati = []): void
    {
        $this->associazione->impostazioni(AppuntamentiSettings::class)->aggiorna($dati + ['attivi' => true, 'preavviso' => 24, 'avanti' => 10, 'massimo' => 1, 'istruzioni' => 'Porta la tessera.']);
    }

    /** @param  array<string, mixed>  $dati */
    private function socio(string $nome, array $dati = []): Socio
    {
        return Socio::factory()->conAccessoAreaSoci()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => $nome, 'cognome' => 'Neri', 'email' => mb_strtolower($nome).'@example.com', 'stato' => Socio::STATO_ATTIVO]);
    }

    private function fascia(int $giorno, string $dalle, string $alle, ?Sede $sede = null): FasciaAppuntamento
    {
        return FasciaAppuntamento::create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede?->id, 'giorno' => $giorno, 'dalle' => $dalle, 'alle' => $alle, 'durata' => 20]);
    }

    private function appuntamento(string $inizio, ?Socio $socio = null): Appuntamento
    {
        return Appuntamento::create(['associazione_id' => $this->associazione->id, 'socio_id' => ($socio ?? $this->socio)->id, 'inizio' => $inizio, 'fine' => date('Y-m-d H:i:s', (int) strtotime($inizio) + 1200), 'motivo' => 'Una cosa delicata']);
    }

    private function comeSocio(?Socio $socio = null): self
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs(($socio ?? $this->socio)->unsetRelations(), 'socio');
    }

    private function comeStaff(?Utente $utente = null): self
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($utente ?? $this->admin, 'web')->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function prende(string $inizio, ?Socio $socio = null, ?FasciaAppuntamento $fascia = null): TestResponse
    {
        return $this->comeSocio($socio)->post(route('area-soci.appuntamenti.store'), ['posto' => ($fascia ?? $this->martedi)->id.' '.$inizio, 'motivo' => 'Una cosa delicata']);
    }

    /** @return list<string> */
    private function liberi(?Socio $socio = null): array
    {
        return array_map(fn (array $p): string => $p['inizio']->format('Y-m-d H:i'), app(AppuntamentiSegreteria::class)->liberi($socio ?? $this->socio, $this->associazione));
    }

    public function test_posti_liberi_con_preavviso_orizzonte_e_chiusure(): void
    {
        // Domani alle 9 mancano 23 ore: il primo buono è alle 10, che è già fuori fascia
        $this->assertSame(['2027-03-09 09:00', '2027-03-09 09:20', '2027-03-09 09:40'], $this->liberi());
        $this->imposta(['preavviso' => 23]);
        $this->assertSame('2027-03-02 09:00', $this->liberi()[0]);
        $this->assertCount(6, $this->liberi());

        Chiusura::create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Ponte', 'dal' => '2027-03-09', 'al' => '2027-03-09']);
        $this->assertCount(3, $this->liberi());
        $this->imposta(['preavviso' => 0, 'avanti' => 1]);
        $this->assertSame(['2027-03-02 09:00', '2027-03-02 09:20', '2027-03-02 09:40'], $this->liberi());

        // L'ultimo posto deve finire entro la fascia
        $this->martedi->update(['alle' => '09:50']);
        $this->assertSame(['2027-03-02 09:00', '2027-03-02 09:20'], $this->liberi());
        $this->imposta(['attivi' => false]);
        $this->assertSame([], $this->liberi());
    }

    public function test_spento_di_base(): void
    {
        $this->assertFalse(Associazione::factory()->create()->impostazioni(AppuntamentiSettings::class)->attivi);
        $this->imposta(['attivi' => false]);
        $this->comeSocio()->get(route('area-soci.appuntamenti'))->assertNotFound();
        $this->prende('2027-03-09 09:00')->assertNotFound();
        $this->get(route('area-soci.dashboard'))->assertDontSee(route('area-soci.appuntamenti'), false);

        // Chi l'ha già preso lo vede e lo può disdire
        $preso = $this->appuntamento('2027-03-09 09:00');
        $this->comeSocio()->get(route('area-soci.appuntamenti'))->assertOk()->assertSee('martedì 9 marzo, 9:00')->assertDontSee('name="posto"', false);
        $this->delete(route('area-soci.appuntamenti.disdici', $preso))->assertSessionHas('success');
    }

    public function test_prenotazione_conferma_e_calendario(): void
    {
        $this->comeSocio()->get(route('area-soci.appuntamenti'))->assertOk()->assertSee('Porta la tessera.')->assertSee('09:20');
        $this->prende('2027-03-09 09:20')->assertSessionHas('success', 'Appuntamento preso: martedì 9 marzo, 9:20.');
        $preso = Appuntamento::query()->sole();
        $this->assertSame(['2027-03-09 09:20:00', '2027-03-09 09:40:00', 'Una cosa delicata', false], [$preso->inizio->toDateTimeString(), $preso->fine->toDateTimeString(), $preso->motivo, $preso->da_tutore]);

        // Allo staff niente motivo nell'email
        Notification::assertSentTo($this->admin, AppuntamentoNotification::class, function (AppuntamentoNotification $n): bool {
            $email = $n->toMail($this->admin);

            return $email->subject === 'Appuntamento: martedì 9 marzo, 9:20' && str_contains($email->introLines[0], 'Anna Neri') && ! str_contains((string) json_encode([$email->introLines, $n->toArray($this->admin)]), 'delicata');
        });
        Notification::assertSentOnDemand(AppuntamentoNotification::class, function (AppuntamentoNotification $n, array $canali, AnonymousNotifiable $a): bool {
            $email = $n->toMail($a);
            $ics = $email->rawAttachments[0]['data'];

            return $a->routes['mail'] === 'anna@example.com' && $email->subject === 'Appuntamento confermato: martedì 9 marzo, 9:20' && in_array('Porta la tessera.', $email->introLines, true)
                && str_contains($ics, 'BEGIN:VEVENT') && ! str_contains($ics, 'delicata');
        });

        $ics = $this->comeSocio()->get(route('area-soci.appuntamenti.calendario', $preso))->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=UTF-8')->getContent();
        // Le 9:20 in Italia
        $this->assertStringContainsString('DTSTART:20270309T082000Z', (string) $ics);
        $voci = app(CalendarioPersonaleService::class)->vociSocio($this->socio, $this->associazione);
        $this->assertTrue($voci->contains(fn (VoceCalendario $v): bool => str_starts_with($v->uid, 'appuntamento-'.$preso->id) && ! $v->annullata));
        $this->comeStaff()->get(route('appuntamenti.index'))->assertOk()->assertSee('Anna Neri')->assertSee('Una cosa delicata');
    }

    public function test_doppia_prenotazione_massimo_e_posti_inventati(): void
    {
        $bruno = $this->socio('Bruno');
        $this->prende('2027-03-09 09:00')->assertSessionHas('success');
        $this->prende('2027-03-09 09:00', $bruno)->assertSessionHasErrors(['appuntamento' => 'Questo orario non è più libero: scegline un altro.']);
        $this->comeSocio($bruno)->get(route('area-soci.appuntamenti'))->assertDontSee('2027-03-09 09:00')->assertSee('2027-03-09 09:20');
        $this->prende('2027-03-09 09:20')->assertSessionHasErrors(['appuntamento' => 'Hai già un appuntamento: disdicilo per prenderne un altro.']);
        $this->comeSocio()->get(route('area-soci.appuntamenti'))->assertDontSee('name="posto"', false);

        foreach (['2027-03-09 09:10', '2027-03-10 09:20', '2027-03-02 09:00', '2027-06-01 09:00'] as $inizio) {
            $this->prende($inizio, $bruno)->assertSessionHasErrors('appuntamento');
        }
        $altra = Associazione::factory()->create();
        $altrui = FasciaAppuntamento::create(['associazione_id' => $altra->id, 'giorno' => 2, 'dalle' => '09:00', 'alle' => '10:00', 'durata' => 20]);
        $this->prende('2027-03-09 09:20', $bruno, $altrui)->assertSessionHasErrors('appuntamento');
        $this->comeSocio($bruno)->post(route('area-soci.appuntamenti.store'), ['posto' => 'x'])->assertSessionHasErrors('posto');
        $this->assertSame(1, Appuntamento::query()->withoutGlobalScopes()->count());

        // Tolta e rimessa la fascia, il posto già preso resta occupato
        $this->comeStaff()->delete(route('appuntamenti.orari.destroy', $this->martedi))->assertSessionHas('success');
        $this->fascia(2, '09:00', '10:00');
        $this->assertNotContains('2027-03-09 09:00', $this->liberi($bruno));
    }

    public function test_disdetta_del_socio(): void
    {
        $preso = $this->appuntamento('2027-03-09 09:00');
        $this->comeSocio($this->socio('Bruno'))->delete(route('area-soci.appuntamenti.disdici', $preso))->assertNotFound();
        $this->get(route('area-soci.appuntamenti.calendario', $preso))->assertNotFound();
        $this->comeSocio()->delete(route('area-soci.appuntamenti.disdici', $preso))->assertSessionHas('success', 'Appuntamento disdetto.');
        $this->assertNotNull($preso->fresh()->disdetto_il);
        $this->assertContains('2027-03-09 09:00', $this->liberi());
        Notification::assertSentTo($this->admin, AppuntamentoNotification::class, fn (AppuntamentoNotification $n): bool => $n->toMail($this->admin)->subject === 'Appuntamento disdetto: martedì 9 marzo, 9:00');
        $this->delete(route('area-soci.appuntamenti.disdici', $preso))->assertNotFound();
        // Nel calendario personale la voce cambia, non sparisce
        $voce = app(CalendarioPersonaleService::class)->vociSocio($this->socio, $this->associazione)->sole(fn (VoceCalendario $v): bool => str_starts_with($v->uid, 'appuntamento-'));
        $this->assertSame([true, 1], [$voce->annullata, $voce->revisione]);
    }

    public function test_annullato_dalla_segreteria(): void
    {
        $preso = $this->appuntamento('2027-03-09 09:00');
        Chiusura::create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Assemblea', 'dal' => '2027-03-09', 'al' => '2027-03-09']);
        $this->comeStaff()->get(route('appuntamenti.index'))->assertSee('Quel giorno siete chiusi: Assemblea');
        $this->get(route('appuntamenti.index', ['dal' => '2027-03-10']))->assertOk()->assertDontSee('Anna Neri');
        $this->get(route('appuntamenti.index', ['dal' => 'domani']))->assertOk()->assertSee('Anna Neri');
        $this->post(route('appuntamenti.annulla', $preso), ['messaggio' => 'Siamo in assemblea.'])->assertSessionHas('success', 'Appuntamento annullato: il socio riceve un\'email.');
        Notification::assertSentOnDemand(AppuntamentoNotification::class, function (AppuntamentoNotification $n, array $c, AnonymousNotifiable $a): bool {
            $email = $n->toMail($a);

            return str_starts_with($email->subject, 'Appuntamento annullato') && in_array('Siamo in assemblea.', $email->introLines, true) && str_contains($email->rawAttachments[0]['data'], 'STATUS:CANCELLED');
        });
        $this->post(route('appuntamenti.annulla', $preso))->assertSessionHasErrors('appuntamento');

        $senza = $this->appuntamento('2027-03-09 09:20', $this->socio('Dario', ['email' => null]));
        $this->post(route('appuntamenti.annulla', $senza))->assertSessionHas('success', 'Appuntamento annullato. Manca un indirizzo email che funziona: avvisa tu il socio.');
        $passato = $this->appuntamento('2027-02-23 09:00');
        $this->post(route('appuntamenti.annulla', $passato))->assertSessionHasErrors('appuntamento');
    }

    public function test_promemoria_il_giorno_prima_una_volta_sola(): void
    {
        $domani = $this->appuntamento('2027-03-02 09:00');
        $this->appuntamento('2027-03-03 09:00');
        $this->appuntamento('2027-03-02 09:20', $this->socio('Bruno'))->update(['disdetto_il' => now()]);
        $this->appuntamento('2027-03-02 09:40', $this->socio('Dario', ['email' => null]));
        $this->artisan('appuntamenti:promemoria')->expectsOutput('Promemoria appuntamenti inviati: 1')->assertSuccessful();
        $this->artisan('appuntamenti:promemoria')->expectsOutput('Promemoria appuntamenti inviati: 0')->assertSuccessful();
        $this->assertNotNull($domani->fresh()->promemoria_il);
        Notification::assertSentOnDemandTimes(AppuntamentoNotification::class, 1);
        Notification::assertSentOnDemand(AppuntamentoNotification::class, fn (AppuntamentoNotification $n, array $c, AnonymousNotifiable $a): bool => $n->toMail($a)->subject === 'Domani hai un appuntamento: martedì 2 marzo, 9:00' && $n->toMail($a)->rawAttachments === []);

        // La mezzanotte che conta è quella italiana
        $this->travelTo('2027-03-01 23:30:00');
        $this->artisan('appuntamenti:promemoria')->expectsOutput('Promemoria appuntamenti inviati: 1');
        $this->associazione->update(['attiva' => false]);
        $this->appuntamento('2027-03-03 10:00');
        $this->artisan('appuntamenti:promemoria')->expectsOutput('Promemoria appuntamenti inviati: 0');
    }

    public function test_orari_e_impostazioni(): void
    {
        $orario = ['giorno' => 4, 'dalle' => '15:00', 'alle' => '17:00', 'durata' => 30];
        $salva = fn (array $d) => $this->comeStaff()->post(route('appuntamenti.orari.store'), $d);
        $salva($orario)->assertSessionHas('success', 'Orario aggiunto.');
        $salva(['dalle' => '16:30', 'alle' => '18:00'] + $orario)->assertSessionHasErrors('dalle');
        $salva(['dalle' => '17:00', 'alle' => '18:00'] + $orario)->assertSessionHasNoErrors();
        $salva(['giorno' => 5, 'durata' => 121] + $orario)->assertSessionHasErrors('durata');
        $salva(['giorno' => 8, 'dalle' => '9', 'alle' => '08:00', 'durata' => 4, 'sede_id' => 'x'] + $orario)->assertSessionHasErrors(['giorno', 'dalle', 'durata', 'sede_id']);
        $altrui = Sede::create(['associazione_id' => Associazione::factory()->create()->id, 'nome' => 'Altrove']);
        $salva(['giorno' => 5, 'sede_id' => $altrui->id] + $orario)->assertSessionHasErrors('sede_id');
        $this->get(route('appuntamenti.index'))->assertSee('Giovedì 15:00–17:00, 30 minuti');

        $dati = ['attivi' => 1, 'preavviso' => 48, 'avanti' => 20, 'massimo' => 2, 'istruzioni' => ' Primo piano '];
        $this->put(route('appuntamenti.impostazioni'), ['preavviso' => 337, 'avanti' => 61, 'massimo' => 0] + $dati)->assertSessionHasErrors(['preavviso', 'avanti', 'massimo']);
        $this->put(route('appuntamenti.impostazioni'), $dati)->assertSessionHas('success');
        $i = $this->associazione->fresh()->impostazioni(AppuntamentiSettings::class);
        $this->assertSame([true, 48, 20, 2, 'Primo piano'], [$i->attivi, $i->preavviso, $i->avanti, $i->massimo, $i->istruzioni]);
    }

    public function test_sedi_e_permessi(): void
    {
        $nord = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $sud = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        // Stesso orario in due sportelli diversi: si può
        $delNord = $this->fascia(2, '09:00', '09:20', $nord);
        $nora = $this->socio('Nora', ['sede_id' => $nord->id]);
        $this->assertCount(4, $this->liberi($nora));
        $sara = $this->socio('Sara', ['sede_id' => $sud->id]);
        $this->assertCount(3, $this->liberi($sara));
        $this->assertCount(3, $this->liberi());
        $this->prende('2027-03-09 09:00', null, $delNord)->assertSessionHasErrors('appuntamento');
        $this->prende('2027-03-09 09:00', $nora, $delNord)->assertSessionHas('success');
        $this->assertContains('2027-03-09 09:00', $this->liberi());
        Chiusura::create(['associazione_id' => $this->associazione->id, 'sede_id' => $nord->id, 'descrizione' => 'Lavori', 'dal' => '2027-03-09', 'al' => '2027-03-09']);
        $this->assertCount(3, $this->liberi());

        $diSara = $this->appuntamento('2027-03-09 09:40', $sara);
        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $limitato->syncRoles([]);
        $limitato->syncPermissions(['segreteria.view', 'segreteria.update']);
        $limitato->assegnaSedi([$nord->id]);
        $this->comeStaff($limitato->fresh())->get(route('appuntamenti.index'))->assertOk()->assertSee('Nora Neri')->assertDontSee('Sara Neri')->assertDontSee('Quando ricevete');
        $this->post(route('appuntamenti.annulla', $diSara))->assertNotFound();
        $this->post(route('appuntamenti.orari.store'), [])->assertForbidden();
        $this->delete(route('appuntamenti.orari.destroy', $this->martedi))->assertForbidden();
        $this->put(route('appuntamenti.impostazioni'), [])->assertForbidden();

        $legge = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $legge->syncRoles([]);
        $this->comeStaff($legge->fresh())->get(route('appuntamenti.index'))->assertForbidden();
        $legge->syncPermissions(['segreteria.view']);
        $this->comeStaff($legge->fresh())->get(route('appuntamenti.index'))->assertOk()->assertDontSee('>Annulla<', false);
        $this->post(route('appuntamenti.annulla', $diSara))->assertForbidden();
    }

    public function test_tutore_e_parole_riservate(): void
    {
        $figlia = $this->socio('Figlia', ['data_nascita' => '2015-05-05']);
        $genitore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'genitore@example.com']);
        $tutela = Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $genitore->id, 'socio_id' => $figlia->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now()]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($genitore, 'account')->post(route('pubblico.account.tutele.appuntamenti.store', ['circolo', $tutela]), ['posto' => $this->martedi->id.' 2027-03-09 09:00', 'motivo' => 'Parole del genitore'])->assertSessionHas('success');
        $this->get(route('pubblico.account.tutele.appuntamenti', ['circolo', $tutela]))->assertOk()->assertSee('Parole del genitore');
        $preso = Appuntamento::query()->withoutGlobalScopes()->sole();
        Notification::assertSentOnDemand(AppuntamentoNotification::class, fn (AppuntamentoNotification $n, array $c, AnonymousNotifiable $a): bool => $a->routes['mail'] === 'genitore@example.com' && in_array('L\'appuntamento è per Figlia Neri.', $n->toMail($a)->introLines, true) && $n->toMail($a)->actionUrl === route('pubblico.account.tutele.appuntamenti', ['circolo', $tutela]));

        app()->forgetInstance('tenant.pubblico');
        $this->comeSocio($figlia)->get(route('area-soci.appuntamenti'))->assertOk()->assertDontSee('Parole del genitore')->assertDontSee('name="posto"', false);
        $this->delete(route('area-soci.appuntamenti.disdici', $preso))->assertNotFound();
        $dati = app(DatiPersonali::class);
        $this->assertStringNotContainsString('Parole del genitore', (string) json_encode($dati->socio($figlia->fresh())));
        $this->assertStringContainsString('Parole del genitore', (string) json_encode($dati->account($genitore->fresh())));
        $this->assertFalse(app(CalendarioPersonaleService::class)->vociSocio($figlia, $this->associazione)->contains(fn (VoceCalendario $v): bool => str_starts_with($v->uid, 'appuntamento-')));
        $genitore->fresh()->anonimizza();
        $this->assertNull($preso->fresh());
    }

    public function test_unione_conservazione_e_anonimizzazione(): void
    {
        $doppio = $this->socio('Annina');
        $vecchio = $this->appuntamento('2027-02-23 09:00', $doppio);
        $nuovo = $this->appuntamento('2027-03-30 09:00', $doppio);
        app(MergeSociService::class)->merge($this->socio, $doppio);
        $this->assertSame([$this->socio->id, $this->socio->id], [$vecchio->fresh()->socio_id, $nuovo->fresh()->socio_id]);

        RegolaConservazione::create(['associazione_id' => $this->associazione->id, 'categoria' => 'appuntamenti', 'mesi' => 1]);
        $this->travelTo('2027-04-01 09:00:00');
        $servizio = app(Conservazione::class);
        $servizio->applica($this->associazione->id, $servizio->anteprima($this->associazione->id));
        $this->assertNull($vecchio->fresh());
        $this->assertNotNull($nuovo->fresh());
        app(AnonimizzaSocio::class)->riduci($this->socio->fresh());
        $this->assertNull($nuovo->fresh());
    }
}

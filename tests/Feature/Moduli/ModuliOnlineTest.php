<?php

namespace Tests\Feature\Moduli;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\AttivitaAdmin;
use App\Models\ModuloOnline;
use App\Models\RispostaModulo;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Privacy\DatiPersonali;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Moduli online: costruzione, accesso, limiti, validazione, export e conservazione. */
class ModuliOnlineTest extends TestCase
{
    use RefreshDatabase;

    private const CAMPO = 'c0000000';

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        config(['honeypot.enabled' => false]);
        Storage::fake('media_private');
        Carbon::setTestNow('2027-03-10 09:00:00');
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->app->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function staff(?Associazione $associazione = null, string $ruolo = 'admin_associazione'): Utente
    {
        $associazione ??= $this->associazione;
        $admin = $ruolo === 'admin_associazione';
        $utente = ($admin ? Utente::factory()->adminAssociazione() : Utente::factory()->operatore())->create(['associazione_id' => $associazione->id]);
        $utente->syncRoles([$ruolo]);
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tenant.pubblico');
        $this->actingAs($utente)->withSession(['associazione_id' => $associazione->id]);

        return $utente;
    }

    /**
     * @param  array<string, array<string, mixed>>  $campi  lettera => tipo e altre proprietà
     * @param  array<string, mixed>  $dati
     */
    private function modulo(array $campi = ['a' => ['tipo' => 'text']], array $dati = []): ModuloOnline
    {
        $elenco = [];
        foreach ($campi as $lettera => $campo) {
            $elenco[] = $campo + ['id' => self::CAMPO.$lettera, 'etichetta' => 'Domanda '.$lettera, 'opzioni' => [], 'obbligatorio' => true, 'aiuto' => null];
        }

        return ModuloOnline::query()->withoutGlobalScopes()->create($dati + [
            'associazione_id' => $this->associazione->id, 'titolo' => 'Gita al lago', 'accesso' => 'pubblico', 'pubblicato' => true,
            'informativa' => 'Servono per la gita.', 'giorni_conservazione' => 30, 'campi' => $elenco,
        ]);
    }

    /** @param  array<string, mixed>  $risposte */
    private function dati(array $risposte = ['a' => 'Ciao']): array
    {
        return ['consenso' => '1', 'condizioni' => hash('sha256', "30\nServono per la gita."), 'risposte' => collect($risposte)->mapWithKeys(fn (mixed $v, string $k): array => [self::CAMPO.$k => $v])->all()];
    }

    private function url(ModuloOnline $modulo, ?string $invito = null): string
    {
        return route('pubblico.moduli.store', array_filter([$this->associazione->slug, $modulo->id, 'invito' => $invito]));
    }

    private function socio(string $email = 'anna@example.com', string $stato = 'Attivo'): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Anna', 'cognome' => 'Rossi', 'email' => $email, 'stato' => $stato, 'password_hash' => 'Password-di-prova-1']);
    }

    public function test_si_costruisce_un_modulo_e_le_domande_tengono_il_loro_codice(): void
    {
        $this->staff();
        $base = ['titolo' => 'Adesione', 'accesso' => 'invito', 'pubblicato' => '1', 'informativa' => 'Per la festa', 'giorni_conservazione' => 90];
        $this->get(route('moduli-online.create'))->assertOk();
        $this->post(route('moduli-online.store'), $base + ['campi' => [['etichetta' => '', 'tipo' => 'text']]])->assertSessionHasErrors('campi');
        $this->post(route('moduli-online.store'), $base + ['campi' => [['etichetta' => 'Menu', 'tipo' => 'select']]])->assertSessionHasErrors('campi.0.opzioni');
        $this->post(route('moduli-online.store'), $base + ['campi' => array_fill(0, 2, ['etichetta' => 'Firma', 'tipo' => 'firma'])])->assertSessionHasErrors('campi');
        $this->post(route('moduli-online.store'), $base + ['campi' => [
            ['ordine' => 2, 'etichetta' => 'Menu', 'tipo' => 'select', 'opzioni' => "Carne\n\n Pesce ", 'obbligatorio' => '1'],
            ['ordine' => 1, 'etichetta' => 'Nome', 'tipo' => 'text', 'opzioni' => 'ignorate'],
            ['ordine' => 3, 'etichetta' => '', 'tipo' => 'text'],
        ]])->assertSessionHasNoErrors();

        $modulo = ModuloOnline::query()->sole();
        $this->assertSame(['Nome', 'Menu'], array_column($modulo->campi, 'etichetta'));
        $this->assertSame([[], ['Carne', 'Pesce']], array_column($modulo->campi, 'opzioni'));
        $this->assertSame([false, true], array_column($modulo->campi, 'obbligatorio'));
        $this->assertSame(40, strlen($modulo->invito));

        $id = $modulo->campi[1]['id'];
        $this->get(route('moduli-online.edit', $modulo))->assertOk()->assertSee($id);
        $this->put(route('moduli-online.update', $modulo), $base + ['campi' => [['id' => $id, 'etichetta' => 'Cosa mangi', 'tipo' => 'textarea']]])->assertSessionHasNoErrors();
        $this->assertSame([$id], array_column($modulo->refresh()->campi, 'id'));
        $this->get(route('moduli-online.show', $modulo))->assertOk()->assertSee('invito='.$modulo->invito);
        $this->get(route('moduli-online.index'))->assertOk()->assertSee('Adesione');
    }

    public function test_ogni_tipo_di_domanda_ha_il_suo_controllo(): void
    {
        $modulo = $this->modulo([
            'a' => ['tipo' => 'email'], 'b' => ['tipo' => 'number'], 'c' => ['tipo' => 'date'], 'd' => ['tipo' => 'url'], 'e' => ['tipo' => 'select', 'opzioni' => ['Carne', 'Pesce']],
            'f' => ['tipo' => 'checkbox'], 'g' => ['tipo' => 'text', 'obbligatorio' => false], 'h' => ['tipo' => 'file'],
        ]);
        $this->get(route('pubblico.moduli.show', [$this->associazione->slug, $modulo->id]))->assertOk()->assertSee('Gita al lago')->assertSee('Servono per la gita.');
        $this->post($this->url($modulo), $this->dati(['a' => 'no', 'b' => 'x', 'c' => 'ieri mattina', 'd' => 'x', 'e' => 'Uova', 'h' => UploadedFile::fake()->create('virus.exe', 5)]))
            ->assertSessionHasErrors(array_map(fn (string $l): string => 'risposte.'.self::CAMPO.$l, ['a', 'b', 'c', 'd', 'e', 'f', 'h']))->assertSessionDoesntHaveErrors('risposte.'.self::CAMPO.'g');
        $buoni = ['a' => 'a@example.com', 'b' => '3', 'c' => '2027-04-01', 'd' => 'https://example.com', 'e' => 'Pesce', 'f' => '1', 'h' => UploadedFile::fake()->image('Foto mia.jpg', 40, 40)];
        $this->post($this->url($modulo), ['consenso' => null] + $this->dati($buoni))->assertSessionHasErrors('consenso');
        $this->assertSame(0, RispostaModulo::query()->withoutGlobalScopes()->count());

        $this->post($this->url($modulo), $this->dati($buoni))->assertSessionHasNoErrors()->assertRedirect();
        $risposta = RispostaModulo::query()->withoutGlobalScopes()->sole();
        $this->assertNull($risposta->socio_id);
        $this->assertSame('Servono per la gita.', $risposta->informativa);
        $this->assertSame(['01/04/2027', 'Pesce', 'Sì', '', 'Foto mia.jpg'], array_map(fn (string $l): string => $risposta->testo(self::CAMPO.$l), ['c', 'e', 'f', 'g', 'h']));
        $file = $risposta->file(self::CAMPO.'h');
        $this->assertNotSame('Foto mia.jpg', $file->file_name);

        $this->staff();
        $this->get(route('moduli-online.show', $modulo))->assertOk()->assertSee('Foto mia.jpg');
        $this->get(route('allegati.download', ['risposte-modulo', $risposta->id, $file->id]))->assertOk();
        $this->post(route('allegati.store', ['risposte-modulo', $risposta->id]), ['file' => UploadedFile::fake()->create('x.pdf', 5)])->assertForbidden();
        $this->delete(route('moduli-online.risposte.destroy', $risposta))->assertRedirect();
        Storage::disk('media_private')->assertMissing($file->getPathRelativeToRoot());
    }

    public function test_la_firma_si_scrive_o_si_disegna(): void
    {
        $modulo = $this->modulo(['a' => ['tipo' => 'firma']]);
        // La spunta per firmare scrivendo è legata alla sua spiegazione, per chi usa un lettore di schermo
        $pagina = (string) $this->get(route('pubblico.moduli.show', [$this->associazione->slug, $modulo->id]))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="campo-firma_digitata"[^>]*aria-describedby="aiuto-firma_digitata"/', $pagina);
        $this->assertStringContainsString('id="aiuto-firma_digitata"', $pagina);
        $this->post($this->url($modulo), ['consenso' => '1', 'condizioni' => $modulo->condizioni()])->assertSessionHasErrors('firma_png');
        $this->post($this->url($modulo), ['consenso' => '1', 'condizioni' => $modulo->condizioni(), 'firma_png' => 'data:image/png;base64,xx', 'firma_nome' => 'Anna'])->assertSessionHasErrors('firma_png');
        $this->post($this->url($modulo), ['consenso' => '1', 'condizioni' => $modulo->condizioni(), 'firma_digitata' => '1'])->assertSessionHasErrors('firma_nome');
        $this->post($this->url($modulo), ['consenso' => '1', 'condizioni' => $modulo->condizioni(), 'firma_digitata' => '1', 'firma_png' => '', 'firma_nome' => 'Anna Rossi'])->assertSessionHasNoErrors();
        $risposta = RispostaModulo::query()->withoutGlobalScopes()->sole();
        $this->assertSame('Anna Rossi', $risposta->testo(self::CAMPO.'a'));
        $this->assertSame('image/png', $risposta->file(self::CAMPO.'a')->mime_type);
    }

    public function test_periodo_limite_e_bozza(): void
    {
        $modulo = $this->modulo(dati: ['limite' => 1, 'crea_attivita' => true, 'aperto_al' => '2027-03-10 10:30:00']);
        // Le 9 in UTC sono le 10 in Italia
        $this->post($this->url($modulo), $this->dati())->assertSessionHasNoErrors();
        $this->post($this->url($modulo), $this->dati())->assertSessionHasErrors('modulo');
        $modulo->update(['limite' => 3]);
        $this->post($this->url($modulo), $this->dati())->assertSessionHasNoErrors();
        $this->assertSame(1, AttivitaAdmin::query()->withoutGlobalScopes()->count());

        Carbon::setTestNow('2027-03-10 09:31:00');
        $this->get(route('pubblico.moduli.show', [$this->associazione->slug, $modulo->id]))->assertOk()->assertSee('Questo modulo è chiuso.');
        $this->post($this->url($modulo), $this->dati())->assertSessionHasErrors('modulo');
        $modulo->update(['aperto_al' => null, 'aperto_dal' => '2027-03-11 08:00:00']);
        $this->post($this->url($modulo), $this->dati())->assertSessionHasErrors('modulo');
        $modulo->update(['pubblicato' => false]);
        $this->get(route('pubblico.moduli.show', [$this->associazione->slug, $modulo->id]))->assertNotFound();
        $this->assertSame(2, $modulo->risposte()->withoutGlobalScopes()->count());
    }

    public function test_solo_i_soci_o_solo_chi_ha_il_link(): void
    {
        $invito = $this->modulo(dati: ['accesso' => 'invito']);
        $this->post($this->url($invito), $this->dati())->assertNotFound();
        $this->post($this->url($invito, 'sbagliato'), $this->dati())->assertNotFound();
        $this->get($this->url($invito, $invito->invito))->assertOk()->assertSee('noindex');
        $this->post($this->url($invito, $invito->invito), $this->dati())->assertSessionHasNoErrors();

        $soci = $this->modulo(dati: ['accesso' => 'soci', 'una_per_socio' => true]);
        $this->get(route('pubblico.moduli.show', [$this->associazione->slug, $soci->id]))->assertOk()->assertSee('riservato ai soci')->assertDontSee('Domanda a');
        $this->post($this->url($soci), $this->dati())->assertForbidden();

        $socio = $this->socio();
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'attivo' => true]);
        $this->actingAs($account, 'account')->post($this->url($soci), $this->dati())->assertSessionHasNoErrors();
        $this->assertSame($socio->id, $soci->risposte()->withoutGlobalScopes()->sole()->socio_id);
        $this->post($this->url($soci), $this->dati())->assertSessionHasErrors('modulo');
        // Chi è entrato in area soci è riconosciuto anche dal link, solo nella sua associazione
        $una = $this->modulo(dati: ['accesso' => 'invito', 'una_per_socio' => true]);
        $bruno = $this->socio('bruno@example.com');
        $altrui = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'stato' => 'Attivo']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($altrui, 'socio')->post($this->url($soci), $this->dati())->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($bruno, 'socio')->post($this->url($soci), $this->dati())->assertSessionHasNoErrors();
        $this->post($this->url($una, $una->invito), $this->dati())->assertSessionHasNoErrors();
        $this->post($this->url($una, $una->invito), $this->dati())->assertSessionHasErrors('modulo');
        $this->assertSame($bruno->id, $una->risposte()->withoutGlobalScopes()->sole()->socio_id);
        // Con una sessione aperta prima del cambio di password bisogna rientrare
        $bruno->refresh()->forceFill(['password_hash' => 'Nuova-Password-2027'])->save();
        $this->app['auth']->forgetGuards();
        $this->actingAs($bruno->fresh(), 'socio')->post($this->url($soci), $this->dati())->assertForbidden();
        // Un account senza scheda di socio non basta
        $estraneo = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'attivo' => true]);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($estraneo, 'account')->post($this->url($soci), $this->dati())->assertForbidden();
    }

    public function test_lo_staff_di_un_altra_associazione_vede_il_modulo_pubblico(): void
    {
        $modulo = $this->modulo();
        $this->staff(Associazione::factory()->create());
        $this->get(route('pubblico.moduli.show', [$this->associazione->slug, $modulo->id]))->assertOk()->assertSee('Gita al lago');
    }

    public function test_si_accetta_solo_l_informativa_che_si_e_letta(): void
    {
        $modulo = $this->modulo();
        $this->get(route('pubblico.moduli.show', [$this->associazione->slug, $modulo->id]))->assertSee($this->dati()['condizioni']);
        $modulo->update(['informativa' => 'Ora servono anche per altro.']);
        $this->post($this->url($modulo), $this->dati())->assertSessionHasErrors('condizioni');
        $this->assertSame(0, RispostaModulo::query()->withoutGlobalScopes()->count());
        $this->post($this->url($modulo), ['condizioni' => $modulo->condizioni()] + $this->dati())->assertSessionHasNoErrors();
    }

    public function test_il_socio_compila_dalla_sua_area_e_ritrova_le_risposte_nei_suoi_dati(): void
    {
        $modulo = $this->modulo(dati: ['accesso' => 'soci']);
        $invito = $this->modulo(dati: ['accesso' => 'invito', 'titolo' => 'Segreto']);
        $altra = Associazione::factory()->create();
        $altrui = $this->modulo(dati: ['associazione_id' => $altra->id, 'titolo' => 'Di altri']);
        $socio = $this->socio();
        $this->actingAs($socio, 'socio')->withSession(['associazione_id' => $this->associazione->id]);
        $this->get(route('area-soci.moduli'))->assertOk()->assertSee('Gita al lago')->assertDontSee('Segreto')->assertDontSee('Di altri');
        $this->get(route('area-soci.moduli.show', $modulo))->assertOk()->assertSee('Domanda a');
        $this->get(route('area-soci.moduli.show', $invito))->assertNotFound();
        $this->post(route('area-soci.moduli.store', $altrui), $this->dati())->assertNotFound();
        $this->post(route('area-soci.moduli.store', $modulo), $this->dati(['a' => 'Vengo in due']))->assertSessionHasNoErrors();

        $export = app(DatiPersonali::class)->socio($socio)['risposte_ai_moduli'];
        $this->assertSame([['domanda' => 'Domanda a', 'risposta' => 'Vengo in due']], $export[0]['risposte']);
        $socio->forceDelete();
        $this->assertSame(0, RispostaModulo::query()->withoutGlobalScopes()->count());
    }

    public function test_l_export_tiene_le_domande_tolte_e_neutralizza_le_formule(): void
    {
        $modulo = $this->modulo(['a' => ['tipo' => 'text'], 'b' => ['tipo' => 'text', 'etichetta' => 'Vecchia']]);
        $this->post($this->url($modulo), $this->dati(['a' => '=SOMMA(1;1)', 'b' => 'resta']))->assertSessionHasNoErrors();
        $modulo->update(['campi' => [$modulo->campi[0]]]);
        $this->staff();
        $csv = $this->get(route('moduli-online.export', $modulo))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=SOMMA(1;1)", $csv);
        $this->assertStringContainsString('Vecchia', $csv);
        $this->assertStringContainsString('resta', $csv);
        $this->assertStringContainsString('10/03/2027 10:00', $csv);
    }

    public function test_le_risposte_le_legge_solo_chi_gestisce_i_moduli_della_sua_associazione(): void
    {
        $modulo = $this->modulo();
        $this->post($this->url($modulo), $this->dati(['a' => 'riservato']))->assertSessionHasNoErrors();
        $risposta = RispostaModulo::query()->withoutGlobalScopes()->sole();

        $lettore = $this->staff(ruolo: 'operatore');
        $lettore->syncRoles([]);
        $lettore->givePermissionTo('comunicazione.view');
        $this->get(route('moduli-online.show', $modulo))->assertOk()->assertDontSee('riservato');
        $this->get(route('moduli-online.export', $modulo))->assertForbidden();
        $this->delete(route('moduli-online.risposte.destroy', $risposta))->assertForbidden();

        $limitato = $this->staff();
        $sede = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $limitato->forceFill(['ruolo' => Utente::RUOLO_OPERATORE, 'limitato_sedi' => true])->save();
        $limitato->sedi()->attach($sede->id);
        $this->get(route('moduli-online.show', $modulo))->assertForbidden();

        $this->staff(Associazione::factory()->create());
        $this->get(route('moduli-online.show', $modulo))->assertNotFound();
        $this->get(route('moduli-online.export', $modulo))->assertNotFound();
        $this->delete(route('moduli-online.risposte.destroy', $risposta))->assertNotFound();
    }

    public function test_le_risposte_vecchie_si_cancellano_da_sole(): void
    {
        $modulo = $this->modulo();
        $this->post($this->url($modulo), $this->dati())->assertSessionHasNoErrors();
        Carbon::setTestNow('2027-04-08 09:00:00');
        $this->post($this->url($modulo), $this->dati(['a' => 'nuova']))->assertSessionHasNoErrors();
        $this->artisan('moduli:cancella-risposte')->assertSuccessful();
        $this->assertSame(2, RispostaModulo::query()->withoutGlobalScopes()->count());
        Carbon::setTestNow('2027-04-10 09:00:00');
        $this->artisan('moduli:cancella-risposte')->assertSuccessful();
        $this->assertSame('nuova', RispostaModulo::query()->withoutGlobalScopes()->sole()->testo(self::CAMPO.'a'));

        // Allungare il termine vale solo per le risposte nuove, accorciarlo per tutte
        $modulo->update(['giorni_conservazione' => 3650]);
        Carbon::setTestNow('2027-05-08 08:00:00');
        $this->artisan('moduli:cancella-risposte')->assertSuccessful();
        $this->assertSame(1, RispostaModulo::query()->withoutGlobalScopes()->count());
        Carbon::setTestNow('2027-05-09 09:00:00');
        $this->artisan('moduli:cancella-risposte')->assertSuccessful();
        $this->assertSame(0, RispostaModulo::query()->withoutGlobalScopes()->count());
    }
}

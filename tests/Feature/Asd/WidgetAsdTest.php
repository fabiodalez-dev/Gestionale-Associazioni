<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\IscrizioneCorso;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\PanoramicaAsd;
use App\Services\Dashboard\PanoramicaDashboard;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\Concerns\DatiIstruttori;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 6 — riquadri "Lezioni di oggi" e "Carnet in esaurimento"
 * della dashboard (PanoramicaAsd), incassato per categoria di quota; solo
 * con la modalità attiva, in vista tenant e per chi vede i corsi.
 */
class WidgetAsdTest extends TestCase
{
    use DatiIstruttori;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->travelTo('2026-11-10 09:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione);
    }

    private function socio(string $cognome): Socio
    {
        return Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Rita',
            'cognome' => $cognome,
            'codice_fiscale' => null,
            'stato' => Socio::STATO_ATTIVO,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function carnet(Socio $socio, int $residui, ?string $scadenza = null, array $attributi = []): Carnet
    {
        return Carnet::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'socio_id' => $socio->id,
            'nome' => 'Carnet 10 ingressi',
            'ingressi_totali' => 10,
            'ingressi_residui' => $residui,
            'data_acquisto' => '2026-09-01',
            'data_scadenza' => $scadenza,
            'stato' => Carnet::STATO_ATTIVO,
        ]);
    }

    /**
     * Lezione di oggi alle 18 con due iscritti attivi (più un ritirato) e un presente.
     */
    private function lezioneConPresenze(): Evento
    {
        $corso = $this->nuovoCorso($this->associazione, ['nome' => 'Nuoto avanzato']);
        $lezione = $this->lezione($corso, Carbon::parse('2026-11-10 18:00'));
        $this->lezione($corso, Carbon::parse('2026-11-11 18:00'));
        $this->lezione($this->nuovoCorso($this->associazione, ['nome' => 'Judo']), Carbon::parse('2026-11-09 18:00'));
        Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Cena sociale', 'data_evento' => '2026-11-10 20:00']);

        foreach ([IscrizioneCorso::STATO_ATTIVA, IscrizioneCorso::STATO_ATTIVA, IscrizioneCorso::STATO_RITIRATA] as $i => $stato) {
            $socio = $this->socio('Iscritto'.$i);
            IscrizioneCorso::query()->withoutGlobalScopes()->create([
                'associazione_id' => $this->associazione->id,
                'corso_id' => $corso->id,
                'socio_id' => $socio->id,
                'stato' => $stato,
                'data_iscrizione' => '2026-09-01',
            ]);
            if ($i === 0) {
                EventoPartecipante::query()->withoutGlobalScopes()->create([
                    'associazione_id' => $this->associazione->id,
                    'evento_id' => $lezione->id,
                    'socio_id' => $socio->id,
                    'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
                ]);
            }
        }

        return $lezione;
    }

    private function dashboard(Utente $utente): string
    {
        return $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id ?? $this->associazione->id])
            ->get('/dashboard')->assertOk()->getContent();
    }

    /**
     * Revisione CodeRabbit di #92: lezione aperta alle prenotazioni, un
     * biglietto da due posti entrati conta due presenti, come nel kiosk.
     */
    public function test_le_presenze_contano_anche_i_posti_entrati_con_le_prenotazioni(): void
    {
        $lezione = $this->lezioneConPresenze();
        Prenotazione::factory()->create([
            'evento_id' => $lezione->id, 'posti' => 2, 'posti_entrati' => 2, 'checkin_at' => now(),
        ]);

        $html = $this->dashboard($this->admin);
        $widget = substr($html, (int) strpos($html, 'data-widget="lezioni-oggi"'));
        $this->assertStringContainsString('3 presenti su 2 iscritti', $widget);
    }

    public function test_lezioni_di_oggi_con_iscritti_presenti_e_kiosk(): void
    {
        $lezione = $this->lezioneConPresenze();

        $html = $this->dashboard($this->admin);

        $this->assertStringContainsString('data-widget="lezioni-oggi"', $html);
        $widget = substr($html, (int) strpos($html, 'data-widget="lezioni-oggi"'));
        $widget = substr($widget, 0, (int) strpos($widget, 'data-widget="carnet-esaurimento"'));
        $this->assertStringContainsString('data-lezione="'.$lezione->id.'"', $widget);
        $this->assertStringContainsString('18:00', $widget);
        $this->assertStringContainsString('Nuoto avanzato', $widget);
        $this->assertStringContainsString('1 presenti su 2 iscritti', $widget);
        $this->assertStringContainsString(route('checkin-kiosk.show', $lezione), $widget);
        $this->assertStringNotContainsString('Judo', $widget);
        $this->assertStringNotContainsString('Cena sociale', $widget);
        $this->assertSame(1, substr_count($widget, 'data-lezione='));
    }

    public function test_il_kiosk_solo_per_chi_puo_fare_il_check_in(): void
    {
        $lezione = $this->lezioneConPresenze();
        Role::findOrCreate('solo_corsi', 'web')->syncPermissions(['corsi.view']);
        $utente = $this->utenteCon('solo_corsi', $this->associazione);

        $html = $this->dashboard($utente);

        $this->assertStringContainsString('data-lezione="'.$lezione->id.'"', $html);
        $this->assertStringNotContainsString(route('checkin-kiosk.show', $lezione), $html);
    }

    public function test_carnet_in_esaurimento_per_soglia_e_scadenza(): void
    {
        $this->associazione->asd()->aggiorna(['carnet_soglia_avviso' => 2]);
        $pochi = $this->carnet($this->socio('Xpochi'), 2);
        $scade = $this->carnet($this->socio('Xscade'), 8, '2026-11-24');
        $this->carnet($this->socio('Xlontano'), 8, '2026-11-25');
        $this->carnet($this->socio('Xpieno'), 3);
        $this->carnet($this->socio('Xesaurito'), 0, null, ['stato' => Carnet::STATO_ESAURITO]);
        $this->carnet($this->socio('Xscaduto'), 1, '2026-11-09');
        $this->carnet($this->socio('Xannullato'), 1, null, ['stato' => Carnet::STATO_ANNULLATO]);

        $html = $this->dashboard($this->admin);
        $widget = substr($html, (int) strpos($html, 'data-widget="carnet-esaurimento"'));
        $widget = substr($widget, 0, (int) strpos($widget, '</ul>'));

        $this->assertStringContainsString('data-carnet="'.$pochi->id.'"', $widget);
        $this->assertStringContainsString('data-carnet="'.$scade->id.'"', $widget);
        $this->assertStringContainsString('scade il 24/11', $widget);
        foreach (['Xlontano', 'Xpieno', 'Xesaurito', 'Xscaduto', 'Xannullato'] as $escluso) {
            $this->assertStringNotContainsString($escluso, $widget, $escluso);
        }
        $this->assertLessThan(strpos($widget, 'Xscade'), strpos($widget, 'Xpochi'), 'Prima i carnet con meno ingressi');

        $this->associazione->asd()->aggiorna(['carnet_soglia_avviso' => 3]);
        $this->assertStringContainsString('Xpieno', $this->dashboard($this->admin));
    }

    public function test_soglia_dei_carnet_nelle_impostazioni(): void
    {
        $this->assertSame(2, $this->associazione->asd()->carnet_soglia_avviso);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('configurazioni.index', ['section' => 'asd']))->assertOk()->assertSee('name="carnet_soglia_avviso"', false);

        $base = ['attiva' => '1', 'tipo_ente' => 'asd', 'certificato_blocco_checkin' => 'nessuno', 'certificato_eta_esenzione' => 6];
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd'), $base + ['carnet_soglia_avviso' => 4])->assertSessionHasNoErrors();
        $this->assertSame(4, $this->associazione->fresh()->asd()->carnet_soglia_avviso);

        // Form senza il campo: resta quella salvata
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd'), $base)->assertSessionHasNoErrors();
        $this->assertSame(4, $this->associazione->fresh()->asd()->carnet_soglia_avviso);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd'), $base + ['carnet_soglia_avviso' => 101])->assertSessionHasErrors('carnet_soglia_avviso');
    }

    public function test_riquadri_assenti_senza_permesso_con_modalita_spenta_e_in_vista_globale(): void
    {
        $this->lezioneConPresenze();
        $this->carnet($this->socio('Xpochi'), 1);

        // Il volontario fa il check-in agli eventi ma non vede i corsi
        $volontario = $this->utenteCon('volontario', $this->associazione);
        $html = $this->dashboard($volontario);
        $this->assertStringNotContainsString('data-widget="lezioni-oggi"', $html);
        $this->assertStringNotContainsString('data-widget="carnet-esaurimento"', $html);

        $superAdmin = Utente::factory()->superAdmin()->create();
        $this->flushSession();
        $html = $this->actingAs($superAdmin)->get('/dashboard')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-widget="lezioni-oggi"', $html);
        $this->actingAs($superAdmin);
        $this->assertNull(app(PanoramicaDashboard::class)->calcola($superAdmin)['asd']);

        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $html = $this->dashboard($this->admin);
        $this->assertStringNotContainsString('data-widget="lezioni-oggi"', $html);
        $this->assertStringNotContainsString('data-widget="carnet-esaurimento"', $html);
        $this->assertStringNotContainsString('data-incassato-categorie', $html);
    }

    public function test_i_permessi_separano_certificati_e_corsi(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $tutti = app(PanoramicaAsd::class)->calcola(fn (string $permesso) => true);
        $this->assertNotNull($tutti);
        $this->assertNotNull($tutti['certificati']);
        $this->assertNotNull($tutti['lezioni']);
        $this->assertNotNull($tutti['carnet']);

        $soloCorsi = app(PanoramicaAsd::class)->calcola(fn (string $permesso) => $permesso === 'corsi.view');
        $this->assertNull($soloCorsi['certificati'] ?? null);
        $this->assertNotNull($soloCorsi['lezioni'] ?? null);

        $soloSoci = app(PanoramicaAsd::class)->calcola(fn (string $permesso) => in_array($permesso, ['soci.view', 'documenti.view'], true));
        $this->assertNotNull($soloSoci['certificati'] ?? null);
        $this->assertNull($soloSoci['lezioni'] ?? null);
        $this->assertNull($soloSoci['carnet'] ?? null);
    }

    public function test_incassato_per_categoria_in_dashboard(): void
    {
        $socio = $this->socio('Xpagante');
        foreach ([[Quota::CATEGORIA_ASSOCIATIVA, 30], [Quota::CATEGORIA_CORSO, 120], [Quota::CATEGORIA_CORSO, 80]] as [$categoria, $importo]) {
            Quota::factory()->create([
                'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => 2026,
                'importo' => $importo, 'categoria' => $categoria, 'data_pagamento' => '2026-10-01',
            ]);
        }

        $html = $this->dashboard($this->admin);
        $this->assertStringContainsString('data-incassato-categorie', $html);
        $this->assertMatchesRegularExpression('/Quota associativa € 30,00<\/span>\s*·\s*<span class="text-nowrap">Corso € 200,00/u', $html);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->assertSame([Quota::CATEGORIA_ASSOCIATIVA => 30.0, Quota::CATEGORIA_CORSO => 200.0], app(PanoramicaAsd::class)->incassatoPerCategoria(2026));
    }
}

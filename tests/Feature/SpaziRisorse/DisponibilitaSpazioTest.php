<?php

namespace Tests\Feature\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Chiusura;
use App\Models\PrenotazioneSpazio;
use App\Models\Sede;
use App\Models\Spazio;
use App\Models\Utente;
use App\Services\SpaziRisorse\DisponibilitaSpazio;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Spazi che non si prenotano nei giorni di chiusura (#36): festività,
 * chiusure della sede dello spazio, prima data aperta e libera.
 */
class DisponibilitaSpazioTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Sede $padova;

    private Sede $vicenza;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-10 09:00:00'); // martedì feriale

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $this->vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
    }

    private function spazio(?Sede $sede = null): Spazio
    {
        return Spazio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede?->id]);
    }

    private function prenota(Spazio $spazio, string $dal, string $al, string $titolo = 'Prove coro')
    {
        return $this->actingAs($this->admin)
            ->from(route('spazi.prenotazioni.index'))
            ->post(route('spazi.prenotazioni.store'), [
                'spazio_id' => $spazio->id, 'titolo' => $titolo, 'dal' => $dal, 'al' => $al,
            ]);
    }

    public function test_rifiuto_a_natale_e_il_2_giugno(): void
    {
        $spazio = $this->spazio();

        $this->prenota($spazio, '2026-12-25T18:00', '2026-12-25T20:00')
            ->assertSessionHasErrors(['dal' => 'Il 25/12/2026 la sede è chiusa (Natale). La prima data aperta e libera con lo stesso orario è domenica 27 dicembre 2026 alle 18:00.']);
        $this->prenota($spazio, '2027-06-02T10:00', '2027-06-02T12:00')
            ->assertSessionHasErrors('dal');

        $this->assertSame(0, PrenotazioneSpazio::query()->count());
    }

    public function test_chiusura_della_sola_sede_dello_spazio(): void
    {
        Chiusura::create(['associazione_id' => $this->associazione->id, 'sede_id' => $this->padova->id, 'descrizione' => 'Disinfestazione', 'dal' => '2026-11-12', 'al' => '2026-11-13']);

        $this->prenota($this->spazio($this->padova), '2026-11-12T18:00', '2026-11-12T20:00')
            ->assertSessionHasErrors(['dal' => 'Il 12/11/2026 la sede è chiusa (Disinfestazione). La prima data aperta e libera con lo stesso orario è sabato 14 novembre 2026 alle 18:00.']);

        $this->prenota($this->spazio($this->vicenza), '2026-11-12T18:00', '2026-11-12T20:00')
            ->assertSessionHasNoErrors();
        $this->assertSame(1, PrenotazioneSpazio::query()->count());
    }

    public function test_intervallo_su_piu_giorni_che_attraversa_una_chiusura(): void
    {
        $spazio = $this->spazio($this->padova);
        Chiusura::create(['associazione_id' => $this->associazione->id, 'sede_id' => $this->padova->id, 'descrizione' => 'Inventario', 'dal' => '2026-11-18', 'al' => '2026-11-18']);

        $this->prenota($spazio, '2026-11-17T09:00', '2026-11-19T18:00', 'Mostra')
            ->assertSessionHasErrors(['dal' => 'Il 18/11/2026 la sede è chiusa (Inventario). La prima data aperta e libera con lo stesso orario è giovedì 19 novembre 2026 alle 09:00.']);

        // Finire a mezzanotte non tocca il giorno dopo
        $this->prenota($spazio, '2026-11-17T20:00', '2026-11-18T00:00', 'Serata')->assertSessionHasNoErrors();
    }

    public function test_prima_data_disponibile_salta_giorni_chiusi_e_occupati(): void
    {
        $spazio = $this->spazio($this->padova);
        Chiusura::create(['associazione_id' => $this->associazione->id, 'sede_id' => $this->padova->id, 'descrizione' => 'Lavori', 'dal' => '2026-11-11', 'al' => '2026-11-12']);
        PrenotazioneSpazio::factory()->create([
            'associazione_id' => $this->associazione->id, 'spazio_id' => $spazio->id,
            'dal' => '2026-11-13 18:30:00', 'al' => '2026-11-13 19:30:00',
        ]);
        $servizio = app(DisponibilitaSpazio::class);

        $prima = $servizio->primaDataDisponibile($spazio, CarbonImmutable::parse('2026-11-11 18:00'), CarbonImmutable::parse('2026-11-11 20:00'));
        $this->assertSame('2026-11-14 18:00', $prima?->format('Y-m-d H:i'));

        // La prenotazione stessa non conta in modifica
        $esistente = PrenotazioneSpazio::query()->sole();
        $this->assertSame('2026-11-13 18:00', $servizio->primaDataDisponibile($spazio, CarbonImmutable::parse('2026-11-13 18:00'), CarbonImmutable::parse('2026-11-13 20:00'), $esistente->id)?->format('Y-m-d H:i'));

        $this->assertSame(['2026-11-11' => 'Lavori', '2026-11-12' => 'Lavori'], $servizio->giorniChiusi($spazio, CarbonImmutable::parse('2026-11-10'), CarbonImmutable::parse('2026-11-13')));
    }

    public function test_modifica_controlla_le_chiusure_solo_se_l_intervallo_cambia(): void
    {
        $spazio = $this->spazio($this->padova);
        $prenotazione = PrenotazioneSpazio::factory()->create([
            'associazione_id' => $this->associazione->id, 'spazio_id' => $spazio->id,
            'titolo' => 'Prove', 'dal' => '2026-11-20 18:00:00', 'al' => '2026-11-20 20:00:00',
        ]);
        // La chiusura arriva dopo la prenotazione
        Chiusura::create(['associazione_id' => $this->associazione->id, 'sede_id' => $this->padova->id, 'descrizione' => 'Assemblea', 'dal' => '2026-11-20', 'al' => '2026-11-20']);

        $this->actingAs($this->admin)->put(route('spazi.prenotazioni.update', $prenotazione), [
            'spazio_id' => $spazio->id, 'titolo' => 'Prove generali', 'dal' => '2026-11-20T18:00', 'al' => '2026-11-20T20:00',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Prove generali', $prenotazione->fresh()->titolo);

        $this->actingAs($this->admin)->put(route('spazi.prenotazioni.update', $prenotazione), [
            'spazio_id' => $spazio->id, 'titolo' => 'Prove generali', 'dal' => '2026-11-20T17:00', 'al' => '2026-11-20T20:00',
        ])->assertSessionHasErrors('dal');
    }

    public function test_calendario_settimanale_mostra_i_giorni_chiusi_e_propone_la_prima_data(): void
    {
        $spazio = $this->spazio($this->padova);
        Chiusura::create(['associazione_id' => $this->associazione->id, 'sede_id' => $this->padova->id, 'descrizione' => 'Lavori', 'dal' => '2026-11-11', 'al' => '2026-11-11']);

        $risposta = $this->actingAs($this->admin)->get(route('spazi.prenotazioni.index', ['spazio' => $spazio->id, 'settimana' => '2026-11-10']));

        $risposta->assertOk()
            ->assertSee('giorno-chiuso', false)
            ->assertSee('Chiuso')
            ->assertSee('Lavori')
            ->assertViewHas('giorniChiusiSettimana', ['2026-11-11' => 'Lavori'])
            // Domani (11/11) è chiuso: la proposta è il 12 alle 9
            ->assertViewHas('proposta', ['dal' => '2026-11-12T09:00', 'al' => '2026-11-12T10:00'])
            ->assertViewHas('chiusurePerSede', fn (array $perSede) => isset($perSede[$this->associazione->id.'|'.$this->padova->id]['2026-12-25']));
    }

    public function test_durata_enorme_non_scorre_i_giorni(): void
    {
        $spazio = $this->spazio($this->padova);
        $servizio = app(DisponibilitaSpazio::class);

        // Prima del limite la ricerca non parte: niente cicli su millenni
        $inizio = microtime(true);
        $this->assertNull($servizio->primaDataDisponibile($spazio, CarbonImmutable::parse('2026-11-11 18:00'), CarbonImmutable::parse('9999-12-31 20:00')));
        $this->assertLessThan(2, microtime(true) - $inizio);

        // La richiesta HTTP si ferma alla validazione
        $this->prenota($spazio, '2026-11-11T18:00', '9999-12-31T20:00')
            ->assertSessionHasErrors(['al' => 'La prenotazione non può durare più di 90 giorni.']);
        // 90 giorni esatti passano la durata (poi li ferma l'Immacolata)
        $this->prenota($spazio, '2026-11-11T18:00', '2027-02-09T18:00')
            ->assertSessionDoesntHaveErrors('al')->assertSessionHasErrors('dal');
        $this->prenota($spazio, '2026-11-11T18:00', '2027-02-09T18:01')->assertSessionHasErrors('al');

        // Dal entro due anni da oggi
        $this->prenota($spazio, '2029-11-11T18:00', '2029-11-11T20:00')->assertSessionHasErrors('dal');
        $this->prenota($spazio, '2023-11-11T18:00', '2023-11-11T20:00')->assertSessionHasErrors('dal');
        $this->prenota($spazio, '0001-01-01T00:00', '9999-12-31T00:00')->assertSessionHasErrors(['dal', 'al']);

        $this->assertSame(0, PrenotazioneSpazio::query()->count());
    }
}

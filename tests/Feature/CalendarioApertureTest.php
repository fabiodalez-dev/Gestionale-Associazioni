<?php

namespace Tests\Feature;

use App\Models\Associazione;
use App\Models\Chiusura;
use App\Models\Sede;
use App\Models\Utente;
use App\Services\Calendario\CalendarioAperture;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Calendario chiusure (#34): festività nazionali e chiusure
 * dell'associazione, per tutte le sedi o per una. I calcoli girano anche
 * da console (comandi pianificati), senza utente né sessione.
 */
class CalendarioApertureTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private CalendarioAperture $calendario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->calendario = app(CalendarioAperture::class);
    }

    private function chiusura(array $dati): Chiusura
    {
        return Chiusura::query()->create([
            'associazione_id' => $this->associazione->id,
            'descrizione' => 'Chiusura',
            ...$dati,
            'al' => $dati['al'] ?? $dati['dal'],
        ]);
    }

    private function giorno(string $data): CarbonImmutable
    {
        return CarbonImmutable::parse($data);
    }

    public function test_senza_chiusure_sono_chiuse_solo_le_festivita(): void
    {
        $id = $this->associazione->id;

        $this->assertTrue($this->calendario->aperto($this->giorno('2026-11-10'), null, $id));
        $this->assertFalse($this->calendario->aperto($this->giorno('2026-08-15'), null, $id));
        $this->assertSame('Natale', $this->calendario->motivoChiusura($this->giorno('2026-12-25'), null, $id));
        // 25 e 26 chiusi, il 27 (domenica) è aperto: le domeniche non sono chiuse d'ufficio
        $this->assertSame('2026-12-27 10:00', $this->calendario->primoGiornoAperto($this->giorno('2026-12-25 10:00'), null, $id)->format('Y-m-d H:i'));
        $this->assertSame([
            '2026-12-25' => 'Natale',
            '2026-12-26' => 'Santo Stefano',
        ], $this->calendario->giorniChiusi($this->giorno('2026-12-20'), $this->giorno('2026-12-31'), null, $id));
    }

    public function test_chiusura_annuale_si_ripete_ogni_anno_anche_a_cavallo_d_anno(): void
    {
        $this->chiusura(['descrizione' => 'Trasloco', 'dal' => '2026-03-02', 'al' => '2026-03-04']);
        $this->chiusura(['descrizione' => 'Ferie invernali', 'dal' => '2026-12-28', 'al' => '2027-01-03', 'annuale' => true]);
        $id = $this->associazione->id;

        $this->assertSame('Trasloco', $this->calendario->motivoChiusura($this->giorno('2026-03-03'), null, $id));
        $this->assertTrue($this->calendario->aperto($this->giorno('2027-03-03'), null, $id), 'Una tantum: l\'anno dopo è aperto');

        $this->assertSame('Ferie invernali', $this->calendario->motivoChiusura($this->giorno('2030-12-30'), null, $id));
        $this->assertSame('Ferie invernali', $this->calendario->motivoChiusura($this->giorno('2031-01-02'), null, $id));
        $this->assertSame('2031-01-04', $this->calendario->primoGiornoAperto($this->giorno('2031-01-02'), null, $id)->toDateString());
        $this->assertTrue($this->calendario->aperto($this->giorno('2025-12-30'), null, $id), 'Prima dell\'anno di inizio non chiude');
    }

    public function test_chiusura_annuale_sul_29_febbraio(): void
    {
        $this->chiusura(['descrizione' => 'Giorno bisestile', 'dal' => '2028-02-29', 'annuale' => true]);
        $id = $this->associazione->id;

        $this->assertFalse($this->calendario->aperto($this->giorno('2032-02-29'), null, $id));
        $this->assertFalse($this->calendario->aperto($this->giorno('2029-02-28'), null, $id), 'Negli anni non bisestili cade il 28');
        $this->assertTrue($this->calendario->aperto($this->giorno('2029-03-01'), null, $id));
        $this->assertTrue($this->calendario->aperto($this->giorno('2032-02-28'), null, $id));
    }

    public function test_chiusure_sospese_non_chiudono(): void
    {
        $chiusura = $this->chiusura(['descrizione' => 'Sospesa', 'dal' => '2026-06-20', 'sospesa' => true]);

        $this->assertTrue($this->calendario->aperto($this->giorno('2026-06-20'), null, $this->associazione->id));

        $chiusura->update(['sospesa' => false]);
        $this->assertFalse($this->calendario->aperto($this->giorno('2026-06-20'), null, $this->associazione->id));
    }

    public function test_chiusura_di_un_altra_sede_non_conta(): void
    {
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $this->chiusura(['sede_id' => $padova->id, 'descrizione' => 'Patrono', 'dal' => '2026-06-13', 'annuale' => true]);
        $this->chiusura(['descrizione' => 'Assemblea', 'dal' => '2026-06-15']);

        $this->assertSame('Patrono', $this->calendario->motivoChiusura($this->giorno('2027-06-13'), $padova));
        $this->assertFalse($this->calendario->aperto($this->giorno('2026-06-13'), $padova->id));
        $this->assertTrue($this->calendario->aperto($this->giorno('2026-06-13'), $vicenza));
        $this->assertTrue($this->calendario->aperto($this->giorno('2026-06-13'), null, $this->associazione->id), 'Senza sede vale il calendario dell\'associazione');
        // Una chiusura senza sede vale per tutte
        $this->assertFalse($this->calendario->aperto($this->giorno('2026-06-15'), $vicenza));
    }

    public function test_chiusure_di_un_altra_associazione_non_contano(): void
    {
        Chiusura::query()->create(['associazione_id' => Associazione::factory()->create()->id, 'descrizione' => 'Altrui', 'dal' => '2026-05-11', 'al' => '2026-05-11']);

        $this->assertTrue($this->calendario->aperto($this->giorno('2026-05-11'), null, $this->associazione->id));
    }

    public function test_primo_giorno_aperto_si_ferma_dopo_un_anno(): void
    {
        $this->chiusura(['descrizione' => 'Sempre chiuso', 'dal' => '2026-01-01', 'al' => '2027-12-31']);

        $this->assertSame('2026-05-04', $this->calendario->primoGiornoAperto($this->giorno('2026-05-04'), null, $this->associazione->id)->toDateString());
    }

    public function test_le_chiusure_si_caricano_una_volta_per_intervallo(): void
    {
        $this->chiusura(['descrizione' => 'Ferie', 'dal' => '2026-08-01', 'al' => '2026-08-31']);

        DB::enableQueryLog();
        $giorni = $this->calendario->giorniChiusi($this->giorno('2026-07-01'), $this->giorno('2026-09-30'), null, $this->associazione->id);
        $query = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'chiusure'))->count();
        DB::disableQueryLog();

        $this->assertSame(1, $query);
        $this->assertCount(31, $giorni);
    }

    public function test_da_console_senza_utente_ne_sessione(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Unica']);
        $this->chiusura(['sede_id' => $sede->id, 'descrizione' => 'Inventario', 'dal' => '2026-11-11']);

        $this->assertNull(auth()->user());
        $this->assertFalse($this->calendario->aperto($this->giorno('2026-11-11'), $sede->id));
        // Senza sede né associazione restano solo le festività
        $this->assertTrue($this->calendario->aperto($this->giorno('2026-11-11')));
        $this->assertFalse($this->calendario->aperto($this->giorno('2026-11-01')));
    }

    public function test_utente_limitato_a_una_sede_vede_le_chiusure_delle_altre_sedi_nei_calcoli(): void
    {
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $this->chiusura(['sede_id' => $vicenza->id, 'descrizione' => 'Lavori', 'dal' => '2026-11-11']);

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $operatore->sedi()->attach($padova->id);
        $this->actingAs($operatore);

        $this->assertSame(0, Chiusura::query()->count(), 'Nelle liste la chiusura di Vicenza non si vede');
        $this->assertFalse($this->calendario->aperto($this->giorno('2026-11-11'), $vicenza->id));
    }

    public function test_pagina_e_gestione_delle_chiusure(): void
    {
        $this->travelTo('2026-11-10 09:00:00');
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($admin)->get(route('chiusure.index'))
            ->assertOk()
            ->assertSee('Calendario chiusure')
            ->assertSee('Festività nazionali 2026')
            ->assertSee('San Francesco d&#039;Assisi', false);

        $this->actingAs($admin)->post(route('chiusure.store'), [
            'descrizione' => 'Ferie estive', 'dal' => '2026-08-03', 'al' => '2026-08-23', 'annuale' => '1',
        ])->assertRedirect(route('chiusure.index'))->assertSessionHasNoErrors();

        $chiusura = Chiusura::query()->sole();
        $this->assertSame($this->associazione->id, $chiusura->associazione_id);
        $this->assertTrue($chiusura->annuale);

        $this->actingAs($admin)->put(route('chiusure.update', $chiusura), [
            'descrizione' => 'Ferie d\'agosto', 'dal' => '2026-08-10',
        ])->assertSessionHasNoErrors();
        $chiusura->refresh();
        $this->assertSame('Ferie d\'agosto', $chiusura->descrizione);
        $this->assertSame('2026-08-10', $chiusura->al->toDateString(), 'Senza "al" dura un giorno');
        $this->assertFalse($chiusura->annuale);

        $this->actingAs($admin)->post(route('chiusure.sospendi', $chiusura));
        $this->assertTrue($chiusura->fresh()->sospesa);
        $this->actingAs($admin)->post(route('chiusure.sospendi', $chiusura));
        $this->assertFalse($chiusura->fresh()->sospesa);

        $this->actingAs($admin)->delete(route('chiusure.destroy', $chiusura));
        $this->assertSame(0, Chiusura::query()->count());
    }

    public function test_validazioni_permessi_e_isolamento(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($admin)->post(route('chiusure.store'), ['descrizione' => 'X', 'dal' => '2026-08-10', 'al' => '2026-08-01'])
            ->assertSessionHasErrors('al');
        $this->actingAs($admin)->post(route('chiusure.store'), ['descrizione' => 'X', 'dal' => '2026-01-01', 'al' => '2027-01-01', 'annuale' => '1'])
            ->assertSessionHasErrors('al');
        $this->assertSame(0, Chiusura::query()->withoutGlobalScopes()->count());

        $altra = Chiusura::query()->create(['associazione_id' => Associazione::factory()->create()->id, 'descrizione' => 'Altrui', 'dal' => '2026-05-11', 'al' => '2026-05-11']);
        $this->actingAs($admin)->delete(route('chiusure.destroy', $altra->id))->assertNotFound();

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($operatore)->get(route('chiusure.index'))->assertForbidden();
        $this->actingAs($operatore)->post(route('chiusure.store'), ['descrizione' => 'X', 'dal' => '2026-08-10'])->assertForbidden();
    }

    public function test_perimetro_delle_sedi_sulle_modifiche(): void
    {
        $this->travelTo('2026-11-10 09:00:00');
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $diTutti = $this->chiusura(['descrizione' => 'Patrono', 'dal' => '2026-06-13']);
        $diVicenza = $this->chiusura(['sede_id' => $vicenza->id, 'descrizione' => 'Lavori', 'dal' => '2026-11-11']);
        $diPadova = $this->chiusura(['sede_id' => $padova->id, 'descrizione' => 'Inventario', 'dal' => '2026-11-12']);

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $operatore->givePermissionTo([Permission::findOrCreate('struttura.view', 'web'), Permission::findOrCreate('struttura.update', 'web')]);
        $operatore->sedi()->attach($padova->id);
        $this->actingAs($operatore);

        // Nuove chiusure: solo della sua sede, la sede è obbligatoria
        $this->post(route('chiusure.store'), ['descrizione' => 'Di tutti', 'dal' => '2026-12-07'])->assertSessionHasErrors('sede_id');
        $this->post(route('chiusure.store'), ['descrizione' => 'Altrui', 'dal' => '2026-12-07', 'sede_id' => $vicenza->id])->assertSessionHasErrors('sede_id');
        $this->post(route('chiusure.store'), ['descrizione' => 'Pulizie', 'dal' => '2026-12-07', 'sede_id' => $padova->id])->assertSessionHasNoErrors();
        $this->assertSame(4, Chiusura::query()->withoutGlobalScopes()->count());

        // Chiusura di tutta l'associazione: visibile ma non modificabile
        $this->put(route('chiusure.update', $diTutti), ['descrizione' => 'X', 'dal' => '2026-06-13', 'sede_id' => $padova->id])->assertForbidden();
        $this->post(route('chiusure.sospendi', $diTutti))->assertForbidden();
        $this->delete(route('chiusure.destroy', $diTutti))->assertForbidden();
        $this->assertFalse($diTutti->fresh()->sospesa);
        $this->get(route('chiusure.index', ['edit' => $diTutti->id]))->assertOk()->assertViewHas('editChiusura', fn ($c) => $c === null);

        // Chiusura di un'altra sede: fuori dal perimetro
        $this->put(route('chiusure.update', $diVicenza), ['descrizione' => 'X', 'dal' => '2026-11-11', 'sede_id' => $padova->id])->assertNotFound();
        $this->delete(route('chiusure.destroy', $diVicenza))->assertNotFound();
        $this->assertSame('Lavori', $diVicenza->fresh()->descrizione);

        // La sua sede sì
        $this->get(route('chiusure.index', ['edit' => $diPadova->id]))->assertViewHas('editChiusura', fn ($c) => $c?->id === $diPadova->id);
        $this->put(route('chiusure.update', $diPadova), ['descrizione' => 'Inventario annuale', 'dal' => '2026-11-12', 'sede_id' => $padova->id])->assertSessionHasNoErrors();
        $this->assertSame('Inventario annuale', $diPadova->fresh()->descrizione);
    }

    public function test_voce_di_sidebar_accanto_a_sedi(): void
    {
        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');

        $this->actingAs($admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('chiusure.index'), false);
    }
}

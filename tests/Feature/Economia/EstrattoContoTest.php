<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\EstrattoContoRiga;
use App\Models\Quota;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Economia\EstrattoContoService;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

/**
 * Issue #61: estratto conto del socio alimentato dalle quote.
 */
class EstrattoContoTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    private EstrattoContoService $servizio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->servizio = app(EstrattoContoService::class);
    }

    private function quota(array $attributi = []): Quota
    {
        return Quota::factory()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->socio->id,
            'importo' => 50,
        ], $attributi));
    }

    public function test_il_saldo_e_la_somma_delle_quote_non_pagate(): void
    {
        $this->quota(['importo' => 50, 'anno' => 2025]);
        $this->quota(['importo' => 30, 'anno' => 2026]);
        $pagata = $this->quota(['importo' => 20, 'anno' => 2024]);
        $pagata->forceFill(['data_pagamento' => OraItaliana::oggi()->toDateString(), 'metodo_pagamento' => 'contanti'])->save();

        $this->assertSame(80.0, $this->servizio->saldo($this->socio));
        $this->assertSame(
            round((float) Quota::query()->where('socio_id', $this->socio->id)->whereNull('data_pagamento')->sum('importo'), 2),
            $this->servizio->saldo($this->socio)
        );
        $this->assertCount(4, $this->servizio->righe($this->socio));
    }

    public function test_cambio_importo_socio_ed_eliminazione_stornano_senza_cancellare(): void
    {
        $quota = $this->quota(['importo' => 50]);
        $quota->update(['importo' => 40]);
        $this->assertSame(40.0, $this->servizio->saldo($this->socio));

        $altro = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $quota->update(['socio_id' => $altro->id]);
        $this->assertSame(0.0, $this->servizio->saldo($this->socio));
        $this->assertSame(40.0, $this->servizio->saldo($altro));

        $quota->delete();
        $this->assertSame(0.0, $this->servizio->saldo($altro));

        // Nessuna riga cancellata: addebito 50, storno, addebito 40, storno, addebito 40 (altro), storno
        $this->assertSame(6, EstrattoContoRiga::query()->count());
        $this->assertSame(3, EstrattoContoRiga::query()->where('tipo', EstrattoContoRiga::TIPO_STORNO)->count());
    }

    public function test_pagamento_e_annullamento_del_pagamento(): void
    {
        $quota = $this->quota(['importo' => 25]);
        $quota->forceFill(['data_pagamento' => OraItaliana::oggi()->toDateString(), 'metodo_pagamento' => 'bonifico'])->save();
        $this->assertSame(0.0, $this->servizio->saldo($this->socio));
        $this->assertSame('bonifico', EstrattoContoRiga::query()->where('tipo', 'pagamento')->value('metodo'));

        // Salvare di nuovo senza cambiare nulla non duplica le righe
        $quota->forceFill(['note' => 'x'])->save();
        $this->assertSame(2, EstrattoContoRiga::query()->count());

        $quota->forceFill(['data_pagamento' => null])->save();
        $this->assertSame(25.0, $this->servizio->saldo($this->socio));
    }

    public function test_storno_manuale_con_motivo_non_ripetibile(): void
    {
        $this->quota(['importo' => 50]);
        $riga = EstrattoContoRiga::query()->sole();

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('soci.estratto-conto.storna', [$this->socio, $riga->id]), ['motivo' => ''])
            ->assertSessionHasErrors('motivo');

        $this->actingAs($this->admin)
            ->post(route('soci.estratto-conto.storna', [$this->socio, $riga->id]), ['motivo' => 'Quota condonata dal consiglio'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(0.0, $this->servizio->saldo($this->socio));
        $this->assertSame(2, EstrattoContoRiga::query()->count());

        $this->actingAs($this->admin)
            ->post(route('soci.estratto-conto.storna', [$this->socio, $riga->id]), ['motivo' => 'di nuovo'])
            ->assertSessionHas('error');
        $this->assertSame(2, EstrattoContoRiga::query()->count());

        $storno = EstrattoContoRiga::query()->where('tipo', 'storno')->sole();
        $this->expectException(InvalidArgumentException::class);
        $this->servizio->storna($storno, 'storno dello storno');
    }

    public function test_la_sincronizzazione_non_annulla_uno_storno_manuale(): void
    {
        $quota = $this->quota(['importo' => 50]);
        $quota->forceFill(['data_pagamento' => OraItaliana::giorno()->subDays(3)->toDateString(), 'metodo_pagamento' => 'contanti'])->save();
        $this->assertSame(0.0, $this->servizio->saldo($this->socio));

        // Pagamento stornato a mano: il socio torna a dovere 50
        $pagamento = EstrattoContoRiga::query()->where('tipo', EstrattoContoRiga::TIPO_PAGAMENTO)->sole();
        $this->servizio->storna($pagamento, 'Assegno risultato scoperto', $this->admin);
        $this->assertSame(50.0, $this->servizio->saldo($this->socio));

        // Cambia la data del pagamento: la sincronizzazione non lo registra di nuovo
        $quota->forceFill(['data_pagamento' => OraItaliana::oggi()->toDateString()])->save();
        $this->assertSame(50.0, $this->servizio->saldo($this->socio));
        $this->servizio->sincronizzaQuota($quota->fresh());
        $this->assertSame(50.0, $this->servizio->saldo($this->socio));
        $this->assertSame(1, EstrattoContoRiga::query()->where('tipo', EstrattoContoRiga::TIPO_PAGAMENTO)->count());
    }

    public function test_un_addebito_condonato_a_mano_resta_condonato(): void
    {
        $quota = $this->quota(['importo' => 50]);
        $addebito = EstrattoContoRiga::query()->sole();
        $this->servizio->storna($addebito, 'Quota condonata dal consiglio', $this->admin);
        $this->assertTrue(EstrattoContoRiga::query()->where('tipo', EstrattoContoRiga::TIPO_STORNO)->sole()->manuale);

        $quota->update(['importo' => 60]);
        $this->servizio->sincronizzaQuota($quota->fresh());
        $this->assertSame(0.0, $this->servizio->saldo($this->socio));
        $this->assertSame(1, EstrattoContoRiga::query()->where('tipo', EstrattoContoRiga::TIPO_ADDEBITO)->count());

        // Gli storni automatici invece non chiudono l'origine: annullato e
        // poi registrato di nuovo, il pagamento torna
        $altra = $this->quota(['importo' => 30, 'anno' => 2020]);
        $altra->forceFill(['data_pagamento' => OraItaliana::oggi()->toDateString(), 'metodo_pagamento' => 'contanti'])->save();
        $altra->forceFill(['data_pagamento' => null])->save();
        $this->assertSame(30.0, $this->servizio->saldo($this->socio));
        $altra->forceFill(['data_pagamento' => OraItaliana::oggi()->toDateString()])->save();
        $this->assertSame(0.0, $this->servizio->saldo($this->socio));
    }

    public function test_l_addebito_registrato_di_nuovo_mantiene_la_data_della_quota(): void
    {
        $this->travelTo(now()->subDays(20));
        $quota = $this->quota(['importo' => 50]);
        $creata = OraItaliana::oggi()->toDateString();
        $this->travelBack();

        $quota->update(['importo' => 40]);

        $addebiti = EstrattoContoRiga::query()->where('tipo', EstrattoContoRiga::TIPO_ADDEBITO)->orderBy('progressivo')->get();
        $this->assertCount(2, $addebiti);
        $this->assertSame($creata, $addebiti[1]->data->toDateString());
        $this->assertSame(OraItaliana::oggi()->toDateString(), EstrattoContoRiga::query()->where('tipo', EstrattoContoRiga::TIPO_STORNO)->sole()->data->toDateString());
    }

    public function test_le_righe_non_si_modificano_ne_si_cancellano(): void
    {
        $this->quota();
        $riga = EstrattoContoRiga::query()->sole();

        try {
            $riga->update(['importo' => 1]);
            $this->fail('Una riga non deve essere modificabile');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $riga->delete();
    }

    public function test_scheda_ed_export_csv(): void
    {
        $this->quota(['importo' => 50, 'anno' => 2026]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('soci.show', ['socio' => $this->socio, 'tab' => 'estratto-conto']))
            ->assertOk()
            ->assertSee('Estratto conto')
            ->assertSee('data-saldo="50.00"', false);

        $csv = $this->actingAs($this->admin)->get(route('soci.estratto-conto.export', $this->socio));
        $csv->assertOk();
        $contenuto = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $contenuto);
        $this->assertStringContainsString('Quota 2026', $contenuto);
        $this->assertStringContainsString(';50,00;', $contenuto);
    }

    public function test_storno_vietato_senza_permesso_di_modificare_le_quote(): void
    {
        $this->quota();
        $riga = EstrattoContoRiga::query()->sole();

        $soloSoci = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $soloSoci->givePermissionTo(['soci.view', 'quote.view']);
        $this->assertFalse($soloSoci->can('quote.update'));

        $this->actingAs($soloSoci)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('soci.estratto-conto.storna', [$this->socio, $riga->id]), ['motivo' => 'Prova'])
            ->assertForbidden();
        $this->assertSame(1, EstrattoContoRiga::query()->count());
        $this->assertSame(50.0, $this->servizio->saldo($this->socio));
    }

    public function test_operatore_limitato_alle_sedi_non_raggiunge_socio_di_un_altra_sede(): void
    {
        $milano = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Milano']);
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $this->socio->forceFill(['sede_id' => $milano->id])->save();
        $this->quota();
        $riga = EstrattoContoRiga::query()->sole();

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->givePermissionTo(['soci.view', 'quote.view', 'quote.update']);
        $operatore->assegnaSedi([$padova->id]);

        $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('soci.estratto-conto.storna', [$this->socio, $riga->id]), ['motivo' => 'Prova'])
            ->assertNotFound();
        $this->get(route('soci.estratto-conto.export', $this->socio))->assertNotFound();
        $this->assertSame(1, EstrattoContoRiga::query()->withoutGlobalScopes()->count());

        // Nella propria sede invece può
        $operatore->assegnaSedi([$milano->id]);
        $this->actingAs($operatore->fresh())
            ->get(route('soci.estratto-conto.export', $this->socio))
            ->assertOk();
    }

    public function test_isolamento_per_tenant_e_per_sede(): void
    {
        $this->quota();
        $altra = Associazione::factory()->create();
        $socioAltra = Socio::factory()->create(['associazione_id' => $altra->id]);
        Quota::factory()->create(['associazione_id' => $altra->id, 'socio_id' => $socioAltra->id]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->assertSame(1, EstrattoContoRiga::query()->count());
        $this->get(route('soci.estratto-conto.export', $socioAltra))->assertNotFound();

        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assignRole(Utente::RUOLO_OPERATORE);
        $operatore->assegnaSedi([$padova->id]);

        // Il socio non è della sede di Padova: l'operatore limitato non vede le sue righe
        $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id]);
        $this->assertSame(0, EstrattoContoRiga::query()->count());
    }
}

<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CategoriaMovimento;
use App\Models\CompensoIstruttore;
use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\Istruttore;
use App\Models\Movimento;
use App\Models\OraIstruttore;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CompensiService;
use App\Services\Asd\OreIstruttoriService;
use App\Services\Economia\PrimaNotaService;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\DatiIstruttori;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 4 — compensi degli istruttori: liquidazione a ore, a
 * lezione e a percentuale sugli incassi dei corsi, niente doppie
 * liquidazioni, pagamento con una sola uscita in prima nota, annullamento
 * ed eliminazione.
 */
class CompensiTest extends TestCase
{
    use DatiIstruttori;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $tesoriere;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-12-05 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->tesoriere = $this->utenteCon('tesoriere', $this->associazione);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function socio(): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
    }

    /**
     * Quota di categoria $categoria collegata a $riferimento, pagata il giorno indicato (null = non pagata).
     */
    private function quota(string $categoria, ?Model $riferimento, float $importo, ?string $pagataIl): Quota
    {
        return Quota::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->socio()->id,
            'anno' => 2026,
            'importo' => $importo,
            'categoria' => $categoria,
            'riferimento_type' => $riferimento?->getMorphClass(),
            'riferimento_id' => $riferimento?->getKey(),
            'data_pagamento' => $pagataIl,
            'stato' => $pagataIl !== null ? Quota::STATO_PAGATA : Quota::STATO_DA_PAGARE,
        ]);
    }

    private function iscrizione(Corso $corso): IscrizioneCorso
    {
        return IscrizioneCorso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'corso_id' => $corso->id,
            'socio_id' => $this->socio()->id,
            'data_iscrizione' => '2026-09-01',
        ]);
    }

    private function carnet(?Corso $corso): Carnet
    {
        return Carnet::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->socio()->id,
            'corso_id' => $corso?->id,
            'nome' => '10 ingressi',
            'ingressi_totali' => 10,
            'ingressi_residui' => 10,
            'data_acquisto' => '2026-11-02',
        ]);
    }

    public function test_liquidazione_a_ore_dal_form_della_scheda(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tariffa_oraria' => 20]);
        $corso = $this->nuovoCorso($this->associazione);
        $this->assegna($istruttore, $corso);
        $ore = app(OreIstruttoriService::class);
        $ore->registraLezioni($istruttore, [$this->lezione($corso, Carbon::parse('2026-11-03 18:00'), 90)->id]);
        $ore->registraManuale($istruttore, Carbon::parse('2026-11-20'), 2);
        $dopo = $ore->registraManuale($istruttore, Carbon::parse('2026-12-02'), 1);

        $this->entraCome($this->tesoriere)
            ->get(route('istruttori.show', [$istruttore, 'dal' => '2026-11-01', 'al' => '2026-11-30']))
            ->assertOk()
            ->assertSee('Compenso dal 01/11/2026 al 30/11/2026')
            ->assertSee('€ 70,00');

        $risposta = $this->post(route('istruttori.compensi.store', $istruttore), ['periodo_dal' => '2026-11-01', 'periodo_al' => '2026-11-30']);
        $compenso = CompensoIstruttore::query()->firstOrFail();
        $risposta->assertRedirect(route('compensi-istruttori.show', $compenso));

        $this->assertSame(3.5, (float) $compenso->ore_totali);
        $this->assertSame(70.0, (float) $compenso->importo_ore);
        $this->assertSame(0.0, (float) $compenso->importo_percentuale);
        $this->assertNull($compenso->base_percentuale);
        $this->assertSame(70.0, (float) $compenso->importo_totale);
        $this->assertSame(2, OraIstruttore::query()->where('compenso_id', $compenso->id)->count());
        $this->assertNull($dopo->fresh()->compenso_id, 'Le ore dopo il periodo restano da liquidare');

        $this->get(route('compensi-istruttori.show', $compenso))->assertOk()
            ->assertSee('Registra il pagamento')
            ->assertSee('Da pagare');
    }

    public function test_compenso_fisso_a_lezione(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tipo_compenso' => Istruttore::COMPENSO_FISSO_LEZIONE, 'tariffa_oraria' => 35]);
        $corso = $this->nuovoCorso($this->associazione);
        $this->assegna($istruttore, $corso);
        app(OreIstruttoriService::class)->registraLezioni($istruttore, [
            $this->lezione($corso, Carbon::parse('2026-11-03 18:00'), 60)->id,
            $this->lezione($corso, Carbon::parse('2026-11-10 18:00'), 120)->id,
        ]);

        $compenso = app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        $this->assertSame(3.0, (float) $compenso->ore_totali);
        $this->assertSame(70.0, (float) $compenso->importo_totale);
    }

    public function test_percentuale_sulle_quote_pagate_dei_suoi_corsi_nel_periodo(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tipo_compenso' => Istruttore::COMPENSO_PERCENTUALE, 'tariffa_oraria' => null, 'percentuale' => 10]);
        $corso = $this->nuovoCorso($this->associazione);
        $centroEstivo = $this->nuovoCorso($this->associazione, ['nome' => 'Centro estivo', 'tipo' => Corso::TIPO_CENTRO_ESTIVO]);
        $altroCorso = $this->nuovoCorso($this->associazione, ['nome' => 'Non suo']);
        $this->assegna($istruttore, $corso);
        $this->assegna($istruttore, $centroEstivo, ['percentuale' => 20]);

        // Contano
        $this->quota(Quota::CATEGORIA_CORSO, $this->iscrizione($corso), 100, '2026-11-05');
        $this->quota(Quota::CATEGORIA_CARNET, $this->carnet($corso), 80, '2026-11-30');
        $this->quota(Quota::CATEGORIA_CENTRO_ESTIVO, $this->iscrizione($centroEstivo), 150, '2026-11-01');
        // Non contano: non pagata, pagata fuori periodo, altro corso, carnet generico, associativa
        $this->quota(Quota::CATEGORIA_CORSO, $this->iscrizione($corso), 999, null);
        $this->quota(Quota::CATEGORIA_CORSO, $this->iscrizione($corso), 999, '2026-10-31');
        $this->quota(Quota::CATEGORIA_CORSO, $this->iscrizione($corso), 999, '2026-12-01');
        $this->quota(Quota::CATEGORIA_CORSO, $this->iscrizione($altroCorso), 999, '2026-11-10');
        $this->quota(Quota::CATEGORIA_CARNET, $this->carnet(null), 999, '2026-11-10');
        $this->quota(Quota::CATEGORIA_ASSOCIATIVA, null, 999, '2026-11-10');

        $calcolo = app(CompensiService::class)->calcola($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $perCorso = collect($calcolo['percentuali'])->mapWithKeys(fn (array $r) => [$r['corso']->nome => [$r['base'], $r['percentuale'], $r['importo']]])->all();
        $this->assertSame([
            'Pallavolo under 14' => [180.0, 10.0, 18.0],
            'Centro estivo' => [150.0, 20.0, 30.0],
        ], $perCorso);

        $compenso = app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $this->assertSame(330.0, (float) $compenso->base_percentuale);
        $this->assertSame(48.0, (float) $compenso->importo_percentuale);
        $this->assertSame(48.0, (float) $compenso->importo_totale);
        $this->assertSame(0.0, (float) $compenso->ore_totali);
    }

    public function test_istruttore_a_ore_con_percentuale_solo_sul_corso_che_la_prevede(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tariffa_oraria' => 20, 'percentuale' => 50]);
        $corso = $this->nuovoCorso($this->associazione);
        $this->assegna($istruttore, $corso);

        // A ore: la percentuale dell'istruttore non vale senza quella del corso
        $this->quota(Quota::CATEGORIA_CORSO, $this->iscrizione($corso), 100, '2026-11-05');
        $this->assertSame([], app(CompensiService::class)->calcola($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))['percentuali']);

        $istruttore->assegnazioni()->update(['percentuale' => 5]);
        $calcolo = app(CompensiService::class)->calcola($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $this->assertSame(5.0, $calcolo['importo_percentuale']);
    }

    public function test_niente_doppia_liquidazione(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tariffa_oraria' => 10, 'percentuale' => 10]);
        $corso = $this->nuovoCorso($this->associazione);
        $this->assegna($istruttore, $corso, ['percentuale' => 10]);
        $this->quota(Quota::CATEGORIA_CORSO, $this->iscrizione($corso), 100, '2026-11-05');
        $ore = app(OreIstruttoriService::class);
        $ore->registraManuale($istruttore, Carbon::parse('2026-11-10'), 2);

        $this->entraCome($this->tesoriere)->post(route('istruttori.compensi.store', $istruttore), ['periodo_dal' => '2026-11-01', 'periodo_al' => '2026-11-30'])
            ->assertSessionHasNoErrors();
        // Stesso periodo o sovrapposto: rifiutato
        $this->post(route('istruttori.compensi.store', $istruttore), ['periodo_dal' => '2026-11-01', 'periodo_al' => '2026-11-30'])
            ->assertSessionHasErrors(['periodo_dal' => 'Il periodo si sovrappone al compenso dal 01/11/2026 al 30/11/2026.']);
        $this->post(route('istruttori.compensi.store', $istruttore), ['periodo_dal' => '2026-11-30', 'periodo_al' => '2026-12-04'])
            ->assertSessionHasErrors('periodo_dal');
        $this->assertSame(1, CompensoIstruttore::query()->count());

        // Periodo successivo: le ore registrate in ritardo nel periodo già
        // liquidato entrano qui, la percentuale non si ripete
        $ore->registraManuale($istruttore, Carbon::parse('2026-11-15'), 1);
        $secondo = app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-04'));
        $this->assertSame(1.0, (float) $secondo->ore_totali);
        $this->assertSame(10.0, (float) $secondo->importo_totale);
        $this->assertSame(0.0, (float) $secondo->importo_percentuale);

        // Nulla da liquidare
        $this->post(route('istruttori.compensi.store', $istruttore), ['periodo_dal' => '2026-12-05', 'periodo_al' => '2026-12-05'])
            ->assertSessionHasErrors(['periodo_dal' => 'Nel periodo non ci sono ore né incassi da liquidare.']);
        $this->post(route('istruttori.compensi.store', $istruttore), ['periodo_dal' => '2026-12-10', 'periodo_al' => '2026-12-06'])
            ->assertSessionHasErrors('periodo_al');
    }

    public function test_pagamento_crea_una_sola_uscita_in_prima_nota(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['nome' => 'Ivo', 'cognome' => 'Pagato', 'tariffa_oraria' => 25]);
        app(OreIstruttoriService::class)->registraManuale($istruttore, Carbon::parse('2026-11-10'), 2);
        $compenso = app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        $this->entraCome($this->tesoriere)->post(route('compensi-istruttori.pagamento', $compenso), ['data_pagamento' => '2026-12-03', 'metodo' => 'bonifico'])
            ->assertRedirect(route('compensi-istruttori.show', $compenso))
            ->assertSessionHas('success', 'Pagamento registrato, con l\'uscita in prima nota.');
        // Doppio invio: rifiutato, nessun secondo movimento
        $this->post(route('compensi-istruttori.pagamento', $compenso), ['data_pagamento' => '2026-12-04', 'metodo' => 'contanti'])
            ->assertSessionHasErrors(['data_pagamento' => 'Il compenso risulta già pagato il 03/12/2026.']);

        $compenso->refresh();
        $this->assertSame('2026-12-03', $compenso->data_pagamento->toDateString());
        $this->assertSame('bonifico', $compenso->metodo);

        $movimenti = Movimento::query()->where('origine_type', $compenso->getMorphClass())->where('origine_id', $compenso->id)->get();
        $this->assertCount(1, $movimenti);
        $movimento = $movimenti->first();
        $this->assertSame(Movimento::TIPO_USCITA, $movimento->tipo);
        $this->assertSame(50.0, (float) $movimento->importo);
        $this->assertSame('2026-12-03', $movimento->data->toDateString());
        $this->assertSame('bonifico', $movimento->metodo);
        $this->assertSame($this->tesoriere->id, $movimento->registrato_da);
        $this->assertSame('Compenso 01/11/2026 – 30/11/2026 — Pagato Ivo', $movimento->descrizione);
        $categoria = CategoriaMovimento::query()->findOrFail($movimento->categoria_id);
        $this->assertSame([PrimaNotaService::CATEGORIA_COMPENSI, CategoriaMovimento::TIPO_USCITA], [$categoria->nome, $categoria->tipo]);

        // Idempotente anche chiamato di nuovo direttamente
        $this->assertNull(app(PrimaNotaService::class)->registraPagamentoCompenso($compenso));
        $this->assertSame(1, Movimento::query()->count());

        // In prima nota come movimento automatico, non modificabile
        $this->get(route('prima-nota.index'))->assertOk()->assertSee('Compenso 01/11/2026 – 30/11/2026')->assertSee('auto');
        $this->delete(route('prima-nota.destroy', $movimento))
            ->assertSessionHas('error', 'I movimenti generati automaticamente dai pagamenti non sono eliminabili.');
        $this->assertNotNull($movimento->fresh());

        $this->get(route('compensi-istruttori.show', $compenso))->assertOk()
            ->assertSee('Pagato il 03/12/2026')
            ->assertSee('Annulla il pagamento');
    }

    public function test_compenso_a_zero_e_compenso_non_pagato_non_creano_movimenti(): void
    {
        $volontario = $this->nuovoIstruttore($this->associazione, ['tipo_compenso' => Istruttore::COMPENSO_NESSUNO, 'tariffa_oraria' => null]);
        app(OreIstruttoriService::class)->registraManuale($volontario, Carbon::parse('2026-11-10'), 2);
        $compenso = app(CompensiService::class)->liquida($volontario, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $this->assertSame(0.0, (float) $compenso->importo_totale);
        $this->assertSame(2.0, (float) $compenso->ore_totali);

        $this->assertNull(app(PrimaNotaService::class)->registraPagamentoCompenso($compenso), 'Non pagato');
        $this->assertNull(app(CompensiService::class)->registraPagamento($compenso, Carbon::parse('2026-12-01'), 'contanti'), 'A zero');
        $this->assertTrue($compenso->fresh()->isPagato());
        $this->assertSame(0, Movimento::query()->count());
    }

    public function test_annullare_il_pagamento_elimina_l_uscita_e_permette_di_ripagare(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        app(OreIstruttoriService::class)->registraManuale($istruttore, Carbon::parse('2026-11-10'), 1);
        $compenso = app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        app(CompensiService::class)->registraPagamento($compenso, Carbon::parse('2026-12-01'), 'bonifico', $this->tesoriere);

        // Pagato: non si elimina
        $this->entraCome($this->tesoriere)->delete(route('compensi-istruttori.destroy', $compenso))
            ->assertSessionHasErrors(['compenso' => 'Il compenso è pagato: annulla prima il pagamento.']);

        $this->delete(route('compensi-istruttori.pagamento.destroy', $compenso))->assertRedirect(route('compensi-istruttori.show', $compenso));
        $this->assertNull($compenso->fresh()->data_pagamento);
        $this->assertNull($compenso->fresh()->metodo);
        $this->assertSame(0, Movimento::query()->count());

        $this->post(route('compensi-istruttori.pagamento', $compenso), ['data_pagamento' => '2026-12-02', 'metodo' => 'contanti'])->assertSessionHasNoErrors();
        $this->assertSame(1, Movimento::query()->count());
        $this->assertSame('2026-12-02', Movimento::query()->value('data') !== null ? Carbon::parse(Movimento::query()->value('data'))->toDateString() : null);
    }

    public function test_eliminare_un_compenso_non_pagato_rimette_le_ore_da_liquidare(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $ora = app(OreIstruttoriService::class)->registraManuale($istruttore, Carbon::parse('2026-11-10'), 1);
        $compenso = app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $this->assertSame($compenso->id, $ora->fresh()->compenso_id);

        $this->entraCome($this->tesoriere)->delete(route('compensi-istruttori.destroy', $compenso))
            ->assertRedirect(route('istruttori.show', $istruttore));
        $this->assertDatabaseMissing('compensi_istruttori', ['id' => $compenso->id]);
        $this->assertNull($ora->fresh()->compenso_id);

        // Si può liquidare di nuovo lo stesso periodo
        app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $this->assertSame(1, CompensoIstruttore::query()->count());
    }

    /**
     * Revisione CodeRabbit di #125: gli importi delle ore vengono dalla
     * stessa lettura bloccante che sceglie le ore da legare, non da una
     * seconda lettura che con REPEATABLE READ può vedere lo snapshot di
     * prima di una modifica concorrente. Una sola lettura delle ore da
     * liquidare, e il compenso è la somma delle ore legate.
     */
    public function test_la_liquidazione_calcola_dalle_ore_lette_con_il_lock(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tariffa_oraria' => 20]);
        $ore = app(OreIstruttoriService::class);
        $riga = $ore->registraManuale($istruttore, Carbon::parse('2026-11-10'), 1);
        $ore->registraManuale($istruttore, Carbon::parse('2026-11-12'), 2);
        $ore->modifica($riga, null, 3);

        $letture = [];
        DB::listen(function ($query) use (&$letture): void {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, '"ore_istruttori"')) {
                $letture[] = $query->sql;
            }
        });
        $compenso = app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        $this->assertCount(1, $letture, implode("\n", $letture));
        $legate = OraIstruttore::query()->where('compenso_id', $compenso->id)->get();
        $this->assertSame(100.0, (float) $compenso->importo_ore);
        $this->assertSame((float) $compenso->importo_ore, round((float) $legate->sum(fn (OraIstruttore $o) => (float) $o->importo), 2));
        $this->assertSame(5.0, (float) $compenso->ore_totali);
    }
}

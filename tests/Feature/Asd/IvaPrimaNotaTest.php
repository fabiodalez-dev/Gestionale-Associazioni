<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Movimento;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\NotaFiscaleRicevuta;
use App\Services\Economia\PrimaNotaService;
use App\Services\Pagamenti\RicevutaService;
use App\Settings\AsdFiscoSettings;
use App\Support\ScorporoIva;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — IVA della prima nota: aliquota, codice di esenzione e IVA
 * detraibile sulle categorie commerciali, istantanea dello scorporo sui
 * movimenti (in centesimi, lo stesso calcolo delle ricevute), gestione
 * delle categorie e riepilogo IVA per periodo. Con la modalità o l'IVA
 * spente nessun movimento ha l'IVA e le pagine non esistono.
 */
class IvaPrimaNotaTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Notification::fake();
        $this->travelTo('2026-11-10 09:00:00');

        $this->associazione = Associazione::factory()->create(['partita_iva' => '01234567890']);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione);
        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => true]);
    }

    private function come(?Utente $utente = null): static
    {
        return $this->actingAs($utente ?? $this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /**
     * @param  array<model-property<CategoriaMovimento>, mixed>  $attributi
     */
    private function categoria(array $attributi = []): CategoriaMovimento
    {
        return CategoriaMovimento::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Bar',
            'tipo' => CategoriaMovimento::TIPO_ENTRATA,
            'natura' => AsdFiscoSettings::NATURA_COMMERCIALE,
            'aliquota_iva' => 22,
        ]);
    }

    /**
     * @param  array<model-property<Movimento>, mixed>  $attributi
     */
    private function movimento(CategoriaMovimento $categoria, float $importo, array $attributi = []): Movimento
    {
        return Movimento::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'tipo' => $categoria->tipo,
            'importo' => $importo,
            'data' => '2026-11-05',
            'categoria_id' => $categoria->id,
            'descrizione' => 'Prova',
        ])->refresh();
    }

    public function test_scorporo_in_centesimi_somma_sempre_al_lordo(): void
    {
        $casi = [
            [10000, 22.0, 8197, 1803],
            [1000, 22.0, 820, 180],
            [99, 22.0, 81, 18],
            [3333, 10.0, 3030, 303],
            [5000, 4.0, 4808, 192],
            [1, 22.0, 1, 0],
            [12345, 5.0, 11757, 588],
            [10000, 0.0, 10000, 0],
        ];

        foreach ($casi as [$lordo, $aliquota, $imponibile, $imposta]) {
            $this->assertSame(['imponibile' => $imponibile, 'imposta' => $imposta], ScorporoIva::centesimi($lordo, $aliquota), "{$lordo} al {$aliquota}%");
        }

        for ($lordo = 1; $lordo <= 5000; $lordo += 7) {
            foreach ([22.0, 10.0, 5.0, 4.0] as $aliquota) {
                $r = ScorporoIva::centesimi($lordo, $aliquota);
                $this->assertSame($lordo, $r['imponibile'] + $r['imposta']);
                // Stesso risultato del calcolo in euro delle ricevute
                $this->assertSame(['imponibile' => $r['imponibile'] / 100.0, 'imposta' => $r['imposta'] / 100.0], NotaFiscaleRicevuta::scorporo($lordo / 100, $aliquota));
            }
        }

        $this->assertSame(902, ScorporoIva::detraibile(1803, 50));
        $this->assertSame(0, ScorporoIva::detraibile(1803, 0));
        $this->assertSame(1803, ScorporoIva::detraibile(1803, 100));
    }

    public function test_movimento_commerciale_salva_lo_scorporo_della_categoria(): void
    {
        $movimento = $this->movimento($this->categoria(), 100);

        $this->assertSame('22.00', $movimento->aliquota_iva);
        $this->assertNull($movimento->natura_iva);
        $this->assertSame('81.97', $movimento->imponibile);
        $this->assertSame('18.03', $movimento->imposta);
        $this->assertNull($movimento->imposta_detraibile);
        $this->assertSame('IVA 22%', $movimento->etichettaIva());
    }

    public function test_senza_aliquota_vale_la_predefinita_e_con_esenzione_l_imposta_e_zero(): void
    {
        $this->associazione->asdFisco()->aggiorna(['aliquota_iva_default' => 10]);

        $predefinita = $this->movimento($this->categoria(['nome' => 'Predefinita', 'aliquota_iva' => null]), 110);
        $this->assertSame('10.00', $predefinita->aliquota_iva);
        $this->assertSame('100.00', $predefinita->imponibile);
        $this->assertSame('10.00', $predefinita->imposta);

        $esente = $this->movimento($this->categoria(['nome' => 'Esente', 'aliquota_iva' => 0, 'natura_iva' => 'N4']), 50);
        $this->assertSame('0.00', $esente->aliquota_iva);
        $this->assertSame('N4', $esente->natura_iva);
        $this->assertSame('50.00', $esente->imponibile);
        $this->assertSame('0.00', $esente->imposta);
        $this->assertSame('N4', $esente->etichettaIva());
    }

    public function test_uscita_commerciale_registra_l_iva_detraibile(): void
    {
        $categoria = $this->categoria(['nome' => 'Attrezzatura bar', 'tipo' => CategoriaMovimento::TIPO_USCITA, 'detraibilita_iva' => 50]);

        $movimento = $this->movimento($categoria, 100);

        $this->assertSame('18.03', $movimento->imposta);
        $this->assertSame('9.02', $movimento->imposta_detraibile);
    }

    public function test_istituzionale_o_natura_del_movimento(): void
    {
        $istituzionale = $this->categoria(['nome' => 'Contributi', 'natura' => AsdFiscoSettings::NATURA_ISTITUZIONALE, 'aliquota_iva' => null]);

        $movimento = $this->movimento($istituzionale, 100);
        $this->assertNull($movimento->imponibile);
        $this->assertNull($movimento->imposta);
        $this->assertFalse($movimento->haIva());

        // La natura propria del movimento prevale sulla categoria: aliquota predefinita
        $commerciale = $this->movimento($istituzionale, 122, ['natura' => AsdFiscoSettings::NATURA_COMMERCIALE]);
        $this->assertSame('22.00', $commerciale->aliquota_iva);
        $this->assertSame('100.00', $commerciale->imponibile);

        // E al contrario: movimento istituzionale in una categoria commerciale
        $this->assertNull($this->movimento($this->categoria(), 100, ['natura' => AsdFiscoSettings::NATURA_ISTITUZIONALE])->imposta);
    }

    public function test_istantanea_non_cambia_con_la_categoria_ma_si_ricalcola_con_l_importo(): void
    {
        $categoria = $this->categoria();
        $movimento = $this->movimento($categoria, 100);

        $categoria->update(['aliquota_iva' => 10]);
        $movimento->update(['descrizione' => 'Altra descrizione']);
        $this->assertSame('18.03', $movimento->refresh()->imposta);

        // Cambia solo l'importo: stessa aliquota salvata, non quella nuova della categoria
        $movimento->update(['importo' => 110]);
        $this->assertSame('22.00', $movimento->refresh()->aliquota_iva);
        $this->assertSame('90.16', $movimento->imponibile);
        $this->assertSame('19.84', $movimento->imposta);

        // Cambia la categoria: si ricostruisce da quella nuova
        $altra = $this->categoria(['nome' => 'Corsi', 'aliquota_iva' => 10]);
        $movimento->update(['categoria_id' => $altra->id]);
        $this->assertSame('10.00', $movimento->refresh()->aliquota_iva);
        $this->assertSame('10.00', $movimento->imposta);
    }

    public function test_correzione_dell_importo_con_iva_o_modalita_spente_tiene_l_aliquota_salvata(): void
    {
        $esente = $this->categoria(['nome' => 'Esente', 'aliquota_iva' => 0, 'natura_iva' => 'N4']);
        $movimento = $this->movimento($this->categoria(), 122);
        $esenteMovimento = $this->movimento($esente, 50);

        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => false]);
        $movimento->update(['importo' => 123]);
        $movimento->refresh();
        $this->assertSame('22.00', $movimento->aliquota_iva);
        $this->assertSame('100.82', $movimento->imponibile);
        $this->assertSame('22.18', $movimento->imposta);

        $esenteMovimento->update(['importo' => 60]);
        $this->assertSame('N4', $esenteMovimento->refresh()->natura_iva);
        $this->assertSame('60.00', $esenteMovimento->imponibile);
        $this->assertSame('0.00', $esenteMovimento->imposta);

        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => true]);
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $movimento->update(['importo' => 244]);
        $this->assertSame('44.00', $movimento->refresh()->imposta);

        // Con l'IVA spenta un cambio di categoria che resta commerciale tiene il trattamento salvato
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => false]);
        $movimento->update(['categoria_id' => $this->categoria(['nome' => 'Corsi', 'aliquota_iva' => 10])->id]);
        $this->assertSame('22.00', $movimento->refresh()->aliquota_iva);
        $this->assertSame('44.00', $movimento->imposta);

        // Diventa istituzionale: l'IVA si toglie anche con l'IVA spenta
        $movimento->update(['natura' => AsdFiscoSettings::NATURA_ISTITUZIONALE]);
        $movimento->refresh();
        $this->assertNull($movimento->aliquota_iva);
        $this->assertNull($movimento->imposta);
    }

    public function test_correzione_dell_importo_non_usa_la_nuova_aliquota_predefinita(): void
    {
        $predefinita = $this->categoria(['nome' => 'Predefinita', 'aliquota_iva' => null]);
        $movimento = $this->movimento($predefinita, 122);
        $this->assertSame('22.00', $movimento->aliquota_iva);

        $this->associazione->asdFisco()->aggiorna(['aliquota_iva_default' => 10]);
        $movimento->update(['importo' => 244]);
        $movimento->refresh();
        $this->assertSame('22.00', $movimento->aliquota_iva);
        $this->assertSame('200.00', $movimento->imponibile);
        $this->assertSame('44.00', $movimento->imposta);
    }

    public function test_correzione_dell_importo_tiene_la_quota_detraibile_salvata(): void
    {
        $categoria = $this->categoria(['nome' => 'Forniture', 'tipo' => CategoriaMovimento::TIPO_USCITA, 'detraibilita_iva' => 50]);
        $movimento = $this->movimento($categoria, 122);
        $this->assertSame('11.00', $movimento->imposta_detraibile);

        $categoria->update(['detraibilita_iva' => 100]);
        $movimento->update(['importo' => 244]);
        $movimento->refresh();
        $this->assertSame('44.00', $movimento->imposta);
        $this->assertSame('22.00', $movimento->imposta_detraibile);
    }

    public function test_commerciale_senza_iva_la_prende_al_salvataggio_con_l_iva_attiva(): void
    {
        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => false]);
        $movimento = $this->movimento($this->categoria(), 122);
        $istituzionale = $this->movimento($this->categoria(['nome' => 'Contributi', 'natura' => AsdFiscoSettings::NATURA_ISTITUZIONALE, 'aliquota_iva' => null]), 100);
        $this->assertNull($movimento->imposta);

        // Con l'IVA ancora spenta un salvataggio non cambia nulla
        $movimento->save();
        $this->assertNull($movimento->refresh()->imposta);

        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => true]);
        $movimento->save();
        $movimento->refresh();
        $this->assertSame('22.00', $movimento->aliquota_iva);
        $this->assertSame('22.00', $movimento->imposta);

        $istituzionale->save();
        $this->assertNull($istituzionale->refresh()->imposta);
    }

    public function test_senza_iva_attiva_o_con_la_modalita_spenta_nessuno_scorporo(): void
    {
        $categoria = $this->categoria();

        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => false]);
        $this->assertNull($this->movimento($categoria, 100)->imposta);

        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => true]);
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $movimento = $this->movimento($categoria, 100);
        $this->assertNull($movimento->imposta);
        $this->assertNull($movimento->aliquota_iva);

        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $this->associazione->update(['partita_iva' => null]);
        $this->assertNull($this->movimento($categoria, 100)->imposta);
    }

    public function test_incasso_di_una_quota_ha_lo_stesso_scorporo_della_ricevuta(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'codice_fiscale' => null]);
        $quota = Quota::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $socio->id,
            'anno' => 2026,
            'importo' => 99.99,
            'tipo' => 'Corso di yoga',
            'categoria' => Quota::CATEGORIA_CORSO,
            'natura' => AsdFiscoSettings::NATURA_COMMERCIALE,
            'aliquota_iva' => 10,
            'data_scadenza' => '2026-12-31',
            'data_pagamento' => '2026-11-05',
            'metodo_pagamento' => 'bonifico',
        ]);
        // La categoria dei corsi ha un'altra aliquota: vale quella della quota, come sulla ricevuta
        $this->categoria(['nome' => PrimaNotaService::CATEGORIA_CORSI, 'aliquota_iva' => 22]);

        $movimento = app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($quota->id)?->refresh();
        $ricevuta = app(RicevutaService::class)->emettiPerQuota($quota)?->refresh();

        $this->assertNotNull($movimento);
        $this->assertNotNull($ricevuta);
        $this->assertSame('10.00', $movimento->aliquota_iva);
        $this->assertSame((float) $ricevuta->imponibile, (float) $movimento->imponibile);
        $this->assertSame((float) $ricevuta->imposta, (float) $movimento->imposta);
        $this->assertSame('90.90', $movimento->imponibile);
        $this->assertSame('9.09', $movimento->imposta);
    }

    public function test_movimento_registrato_dalla_prima_nota_ha_l_iva(): void
    {
        // Il form non manda associazione_id: arriva dal contesto alla creazione
        $categoria = $this->categoria(['tipo' => CategoriaMovimento::TIPO_USCITA, 'nome' => 'Forniture bar', 'detraibilita_iva' => 100]);

        $this->come()->post(route('prima-nota.store'), [
            'tipo' => 'uscita',
            'importo' => '244',
            'data' => '2026-11-05',
            'categoria_id' => $categoria->id,
            'descrizione' => 'Fattura fornitore',
        ])->assertSessionHasNoErrors();

        $movimento = Movimento::query()->withoutGlobalScopes()->where('descrizione', 'Fattura fornitore')->firstOrFail();
        $this->assertSame('200.00', $movimento->imponibile);
        $this->assertSame('44.00', $movimento->imposta);
        $this->assertSame('44.00', $movimento->imposta_detraibile);

        $this->come()->put(route('prima-nota.update', $movimento), [
            'tipo' => 'uscita',
            'importo' => '122',
            'data' => '2026-11-05',
            'categoria_id' => $categoria->id,
            'descrizione' => 'Fattura fornitore',
        ])->assertSessionHasNoErrors();
        $this->assertSame('22.00', $movimento->refresh()->imposta);
    }

    public function test_prima_nota_mostra_l_iva_del_movimento(): void
    {
        $this->movimento($this->categoria(), 100);

        $this->come()->get(route('prima-nota.index'))
            ->assertOk()
            ->assertSee('data-iva-movimento', false)
            ->assertSee('imponibile € 81,97, IVA € 18,03', false)
            ->assertSee(route('riepilogo-iva.index'), false);
    }

    public function test_con_la_modalita_spenta_le_pagine_non_esistono(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => false]);

        $this->come()->get(route('categorie-movimento.index'))->assertNotFound();
        $this->come()->get(route('riepilogo-iva.index'))->assertNotFound();
        $this->come()->post(route('categorie-movimento.store'), ['nome' => 'X', 'tipo' => 'entrata', 'natura' => 'istituzionale'])->assertNotFound();
        $this->come()->get(route('prima-nota.index'))
            ->assertOk()
            ->assertDontSee(route('riepilogo-iva.index'), false)
            ->assertDontSee(route('categorie-movimento.index'), false);
    }

    public function test_crea_e_modifica_una_categoria_commerciale(): void
    {
        $this->come()->post(route('categorie-movimento.store'), [
            'nome' => 'Bar sociale',
            'tipo' => 'uscita',
            'natura' => 'commerciale',
            'aliquota_iva' => '10',
            'natura_iva' => 'N4',
            'detraibilita_iva' => '40',
        ])->assertRedirect(route('categorie-movimento.index'))->assertSessionHasNoErrors();

        $categoria = CategoriaMovimento::query()->withoutGlobalScopes()->where('nome', 'Bar sociale')->firstOrFail();
        $this->assertSame($this->associazione->id, $categoria->associazione_id);
        $this->assertSame('10.00', $categoria->aliquota_iva);
        // Il codice di esenzione vale solo con l'aliquota 0
        $this->assertNull($categoria->natura_iva);
        $this->assertSame(40, $categoria->detraibilita_iva);

        $this->come()->put(route('categorie-movimento.update', $categoria), [
            'nome' => 'Bar sociale',
            'tipo' => 'uscita',
            'natura' => 'istituzionale',
            'aliquota_iva' => '22',
            'detraibilita_iva' => '40',
        ])->assertRedirect(route('categorie-movimento.index'));

        $categoria->refresh();
        $this->assertSame('istituzionale', $categoria->natura);
        $this->assertNull($categoria->aliquota_iva);

        $this->come()->get(route('categorie-movimento.index'))->assertOk()->assertSee('Bar sociale');
    }

    public function test_validazione_della_categoria(): void
    {
        // Aliquota 0 senza codice di esenzione
        $this->come()->post(route('categorie-movimento.store'), [
            'nome' => 'Esente', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '0',
        ])->assertSessionHasErrors('natura_iva');

        // Aliquota fuori elenco
        $this->come()->post(route('categorie-movimento.store'), [
            'nome' => 'Strana', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '7',
        ])->assertSessionHasErrors('aliquota_iva');

        // Nome già usato per lo stesso tipo
        $this->categoria(['nome' => 'Bar']);
        $this->come()->post(route('categorie-movimento.store'), [
            'nome' => 'Bar', 'tipo' => 'entrata', 'natura' => 'istituzionale',
        ])->assertSessionHasErrors('nome');

        // Entrata: la detraibilità resta 100 qualunque valore arrivi
        $this->come()->post(route('categorie-movimento.store'), [
            'nome' => 'Sponsor', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '0', 'natura_iva' => 'N2.2', 'detraibilita_iva' => '10',
        ])->assertSessionHasNoErrors();
        $sponsor = CategoriaMovimento::query()->withoutGlobalScopes()->where('nome', 'Sponsor')->firstOrFail();
        $this->assertSame('N2.2', $sponsor->natura_iva);
        $this->assertSame(100, $sponsor->detraibilita_iva);
    }

    public function test_il_tipo_di_una_categoria_con_movimenti_non_cambia(): void
    {
        $usata = $this->categoria(['nome' => 'Usata']);
        $this->movimento($usata, 10);

        $this->come()->put(route('categorie-movimento.update', $usata), [
            'nome' => 'Usata', 'tipo' => 'uscita', 'natura' => 'commerciale', 'aliquota_iva' => '22',
        ])->assertSessionHasErrors(['tipo' => 'La categoria ha movimenti registrati: non si può cambiare da entrata a uscita o viceversa.']);
        $this->assertSame('entrata', $usata->fresh()?->tipo);

        // Stesso tipo: le altre modifiche passano
        $this->come()->put(route('categorie-movimento.update', $usata), [
            'nome' => 'Usata bene', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '10',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Usata bene', $usata->refresh()->nome);

        // Senza movimenti il tipo si cambia
        $libera = $this->categoria(['nome' => 'Libera']);
        $this->come()->put(route('categorie-movimento.update', $libera), [
            'nome' => 'Libera', 'tipo' => 'uscita', 'natura' => 'istituzionale',
        ])->assertSessionHasNoErrors();
        $this->assertSame('uscita', $libera->fresh()?->tipo);
    }

    public function test_categorie_automatiche_e_con_movimenti_non_si_eliminano(): void
    {
        $quote = app(PrimaNotaService::class)->categoria($this->associazione->id, PrimaNotaService::CATEGORIA_QUOTE, CategoriaMovimento::TIPO_ENTRATA);
        $this->assertNotNull($quote);

        // Nome e tipo restano, la natura si cambia
        $this->come()->put(route('categorie-movimento.update', $quote), [
            'nome' => 'Rinominata', 'tipo' => 'uscita', 'natura' => 'commerciale', 'aliquota_iva' => '',
        ])->assertSessionHasNoErrors();
        $quote->refresh();
        $this->assertSame(PrimaNotaService::CATEGORIA_QUOTE, $quote->nome);
        $this->assertSame('entrata', $quote->tipo);
        $this->assertSame('commerciale', $quote->natura);
        $this->assertNull($quote->aliquota_iva);

        $this->come()->delete(route('categorie-movimento.destroy', $quote))->assertSessionHas('error');
        $this->assertNotNull($quote->fresh());

        $conMovimenti = $this->categoria(['nome' => 'Usata']);
        $this->movimento($conMovimenti, 10);
        $this->come()->delete(route('categorie-movimento.destroy', $conMovimenti))->assertSessionHas('error');
        $this->assertNotNull($conMovimenti->fresh());

        $libera = $this->categoria(['nome' => 'Libera']);
        $this->come()->delete(route('categorie-movimento.destroy', $libera))->assertSessionHas('success');
        $this->assertNull($libera->fresh());
    }

    public function test_permessi_e_isolamento_del_tenant(): void
    {
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->come($operatore)->get(route('categorie-movimento.index'))->assertForbidden();
        $this->come($operatore)->get(route('riepilogo-iva.index'))->assertForbidden();
        $this->come($operatore)->post(route('categorie-movimento.store'), ['nome' => 'X', 'tipo' => 'entrata', 'natura' => 'istituzionale'])->assertForbidden();

        $altra = Associazione::factory()->create();
        $estranea = CategoriaMovimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $altra->id, 'nome' => 'Altrui', 'tipo' => 'entrata',
        ]);
        $this->come()->put(route('categorie-movimento.update', $estranea), ['nome' => 'Mia', 'tipo' => 'entrata', 'natura' => 'commerciale'])->assertNotFound();
        $this->come()->delete(route('categorie-movimento.destroy', $estranea))->assertNotFound();
        $this->assertSame('Altrui', $estranea->fresh()?->nome);
    }

    public function test_solo_chi_gestisce_le_impostazioni_cambia_le_categorie(): void
    {
        // Operatore con tutti i permessi economia ma senza manageSettings
        $contabile = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $contabile->givePermissionTo(array_map(
            fn (string $azione) => Permission::findOrCreate('economia.'.$azione, 'web'),
            ['view', 'create', 'update', 'delete'],
        ));
        $categoria = $this->categoria(['nome' => 'Bar', 'aliquota_iva' => 22]);
        $libera = $this->categoria(['nome' => 'Libera']);

        // Vede l'elenco, senza i comandi di modifica
        $this->come($contabile)->get(route('categorie-movimento.index'))
            ->assertOk()
            ->assertSee('Bar')
            ->assertDontSee('data-update-url=', false)
            ->assertDontSee('id="categoriaModal"', false)
            ->assertDontSee('id="btnNuovaCategoria"', false)
            ->assertDontSee(route('categorie-movimento.destroy', $libera), false);

        $this->come($contabile)->post(route('categorie-movimento.store'), ['nome' => 'Nuova', 'tipo' => 'entrata', 'natura' => 'istituzionale'])->assertForbidden();
        $this->come($contabile)->put(route('categorie-movimento.update', $categoria), [
            'nome' => 'Bar', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '4',
        ])->assertForbidden();
        $this->come($contabile)->delete(route('categorie-movimento.destroy', $libera))->assertForbidden();
        $this->assertSame('22.00', $categoria->fresh()?->aliquota_iva);
        $this->assertNotNull($libera->fresh());

        // Utente limitato a una sede, anche con i permessi: nessuna modifica
        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $limitato->givePermissionTo(Permission::findOrCreate('economia.update', 'web'));
        $this->come($limitato)->put(route('categorie-movimento.update', $categoria), [
            'nome' => 'Bar', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '4',
        ])->assertForbidden();

        // Chi gestisce le impostazioni (admin dell'associazione) può
        $this->come()->get(route('categorie-movimento.index'))->assertOk()->assertSee('data-update-url=', false);
        $this->come()->put(route('categorie-movimento.update', $categoria), [
            'nome' => 'Bar', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '4',
        ])->assertRedirect(route('categorie-movimento.index'));
        $this->assertSame('4.00', $categoria->refresh()->aliquota_iva);
        $this->come()->delete(route('categorie-movimento.destroy', $libera))->assertSessionHas('success');
    }

    public function test_riepilogo_iva_per_periodo_e_aliquota(): void
    {
        $bar = $this->categoria();
        $corsi = $this->categoria(['nome' => 'Corsi', 'aliquota_iva' => 10]);
        $acquisti = $this->categoria(['nome' => 'Forniture', 'tipo' => CategoriaMovimento::TIPO_USCITA, 'detraibilita_iva' => 50]);
        $istituzionale = $this->categoria(['nome' => 'Contributi', 'natura' => AsdFiscoSettings::NATURA_ISTITUZIONALE, 'aliquota_iva' => null]);

        $this->movimento($bar, 122, ['data' => '2026-02-10']);      // IVA 22,00
        $this->movimento($corsi, 110, ['data' => '2026-05-10']);    // IVA 10,00
        $this->movimento($acquisti, 61, ['data' => '2026-05-20']);  // IVA 11,00, detraibile 5,50
        $this->movimento($istituzionale, 500, ['data' => '2026-05-21']);
        $this->movimento($bar, 244, ['data' => '2025-12-31']);      // fuori periodo

        // Commerciale registrato con l'IVA spenta: segnalato, fuori dal saldo
        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => false]);
        $this->movimento($bar, 1000, ['data' => '2026-06-01']);
        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => true]);

        $risposta = $this->come()->get(route('riepilogo-iva.index', ['dal' => '2026-01-01', 'al' => '2026-12-31']))->assertOk();

        $risposta->assertViewHas('saldo', fn (array $saldo) => $saldo === [
            'iva_vendite' => 32.0,
            'iva_acquisti' => 11.0,
            'iva_detraibile' => 5.5,
            'iva_indetraibile' => 5.5,
            'saldo' => 26.5,
        ]);
        $risposta->assertViewHas('senzaIva', 1);
        $risposta->assertViewHas('perPeriodo', function (array $righe) {
            return count($righe) === 4
                && $righe[0]['etichetta'] === '1° trimestre 2026' && $righe[0]['saldo'] === 22.0
                && $righe[1]['saldo'] === 4.5
                && $righe[2]['saldo'] === 0.0;
        });
        $risposta->assertViewHas('perAliquota', function ($righe) {
            return $righe->pluck('trattamento')->all() === ['IVA 22%', 'IVA 10%', 'IVA 22%']
                && $righe->pluck('tipo')->all() === ['entrata', 'entrata', 'uscita'];
        });
        $risposta->assertSee('398/1991')->assertSee('regime IVA ordinario')->assertSee('data-commerciali-senza-iva', false);

        // Per mese: 12 righe, maggio con il suo saldo
        $this->come()->get(route('riepilogo-iva.index', ['dal' => '2026-01-01', 'al' => '2026-12-31', 'per' => 'mese']))
            ->assertOk()
            ->assertViewHas('perPeriodo', fn (array $righe) => count($righe) === 12 && $righe[4]['saldo'] === 4.5 && $righe[4]['etichetta'] === 'Maggio 2026');
    }

    public function test_riepilogo_con_periodo_non_valido_usa_l_anno_in_corso(): void
    {
        $this->come()->get(route('riepilogo-iva.index', ['dal' => '2026-02-30', 'al' => 'ieri']))
            ->assertOk()
            ->assertViewHas('riepilogo', fn ($r) => $r->dal->toDateString() === '2026-01-01' && $r->al->toDateString() === '2026-12-31');

        $this->come()->get(route('riepilogo-iva.index', ['dal' => '2026-12-01', 'al' => '2026-01-01']))
            ->assertOk()
            ->assertViewHas('riepilogo', fn ($r) => $r->dal->toDateString() === '2026-01-01');
    }

    public function test_il_riepilogo_si_scarica_in_csv_con_gli_stessi_numeri(): void
    {
        $bar = $this->categoria();
        $acquisti = $this->categoria(['nome' => 'Forniture', 'tipo' => CategoriaMovimento::TIPO_USCITA, 'detraibilita_iva' => 50]);
        $this->movimento($bar, 122, ['data' => '2026-02-10', 'descrizione' => '=SOMMA(A1)']);
        $this->movimento($acquisti, 61, ['data' => '2026-05-20', 'descrizione' => 'Caffè; "tazzine"']);
        $this->movimento($bar, 244, ['data' => '2025-12-31', 'descrizione' => 'Fuori periodo']);
        $this->movimento($this->categoria(['nome' => 'Contributi', 'natura' => AsdFiscoSettings::NATURA_ISTITUZIONALE, 'aliquota_iva' => null]), 500, ['data' => '2026-05-21', 'descrizione' => 'Senza IVA']);
        $periodo = ['dal' => '2026-01-01', 'al' => '2026-12-31'];

        // Il pulsante porta al file con lo stesso periodo
        $this->come()->get(route('riepilogo-iva.index', $periodo + ['per' => 'mese']))->assertOk()
            ->assertSee(route('riepilogo-iva.export', $periodo + ['per' => 'mese']));

        $risposta = $this->come()->get(route('riepilogo-iva.export', $periodo))->assertOk()->assertDownload('riepilogo-iva-2026-01-01-2026-12-31.csv');
        $csv = $risposta->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $righe = array_map(fn (string $riga): array => str_getcsv($riga, ';', '"', ''), explode("\n", trim(substr($csv, 3))));

        foreach ([
            ['Riepilogo IVA', 'dal 01/01/2026', 'al 31/12/2026'],
            // Chi riceve il file senza la pagina legge che il saldo vale solo nel regime ordinario
            ['Nota', 'Riepilogo di controllo, da far verificare al consulente. Il saldo presuppone il regime IVA ordinario: con il regime forfettario della legge 398/1991 non vale.'],
            ['IVA sulle vendite', '22,00'],
            ['IVA sugli acquisti', '11,00'],
            ['di cui detraibile', '5,50'],
            ['di cui indetraibile', '5,50'],
            ['Saldo (positivo = a debito)', '16,50'],
            ['1° trimestre 2026', '22,00', '0,00', '0,00', '22,00'],
            ['2° trimestre 2026', '0,00', '11,00', '5,50', '-5,50'],
            ['Vendite', 'IVA 22%', '1', '122,00', '100,00', '22,00', ''],
            ['Acquisti', 'IVA 22%', '1', '61,00', '50,00', '11,00', '5,50'],
            // Una descrizione che comincia con = non diventa una formula nel foglio di calcolo
            ['10/02/2026', 'Entrata', 'Bar', "'=SOMMA(A1)", 'IVA 22%', '122,00', '100,00', '22,00', ''],
            ['20/05/2026', 'Uscita', 'Forniture', 'Caffè; "tazzine"', 'IVA 22%', '61,00', '50,00', '11,00', '5,50'],
        ] as $attesa) {
            $this->assertContains($attesa, $righe, implode(' | ', $attesa));
        }
        $this->assertStringNotContainsString('Fuori periodo', $csv);
        $this->assertStringNotContainsString('Senza IVA', $csv);
        $this->assertDatabaseHas('activity_log', ['event' => 'esportato', 'description' => 'Riepilogo IVA', 'causer_id' => $this->admin->id]);

        // Per mese: una riga per ogni mese del periodo
        $mensile = $this->come()->get(route('riepilogo-iva.export', $periodo + ['per' => 'mese']))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Maggio 2026";0,00;11,00;5,50;-5,50', $mensile);
        $this->assertStringNotContainsString('trimestre 2026', $mensile);
    }

    public function test_il_csv_dell_iva_segue_i_permessi_e_la_modalita(): void
    {
        $altra = Associazione::factory()->create();
        Movimento::query()->withoutGlobalScopes()->whereKey($this->movimento($this->categoria(), 122, ['descrizione' => 'Altrui'])->id)
            ->toBase()->update(['associazione_id' => $altra->id]);
        $this->assertStringNotContainsString('Altrui', $this->come()->get(route('riepilogo-iva.export'))->assertOk()->streamedContent());

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->come($operatore)->get(route('riepilogo-iva.export'))->assertForbidden();

        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->come()->get(route('riepilogo-iva.export'))->assertNotFound();
    }
}

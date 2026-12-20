<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\FirmaModulo;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Pagamenti\RicevutaService;
use App\Settings\AsdFiscoSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 6 — nota per la detrazione e chi ha pagato sulle ricevute
 * (NotaFiscaleRicevuta, RicevutaService::emettiPerQuota, Ricevuta::datiStampa,
 * template del PDF, modale di registrazione del pagamento).
 */
class RicevutaDetrazioneTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private const TESTO = 'Spesa sostenuta da {pagante} per {intestatario} (C.F. {codice_fiscale}): {importo} nel {anno}.';

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Notification::fake();
        $this->travelTo('2026-11-10 09:00:00');

        $this->associazione = Associazione::factory()->create(['nome' => 'Polisportiva Prova']);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');

        $this->attivaAsd($this->associazione);
        $this->associazione->asdFisco()->aggiorna(['detrazione_attiva' => true, 'detrazione_testo' => self::TESTO]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function socio(string $nascita = '2016-05-01', array $attributi = []): Socio
    {
        return Socio::factory()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Luca',
            'cognome' => 'Bianchi',
            'codice_fiscale' => null,
            'data_nascita' => $nascita,
            'tutore_nome' => null,
            'tutore_codice_fiscale' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function quotaPagata(Socio $socio, string $metodo = 'bonifico', array $attributi = []): Quota
    {
        return Quota::factory()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'socio_id' => $socio->id,
            'anno' => 2026,
            'importo' => 120,
            'tipo' => 'Corso di nuoto',
            'categoria' => Quota::CATEGORIA_CORSO,
            'data_scadenza' => '2026-12-31',
            'data_pagamento' => '2026-11-05',
            'metodo_pagamento' => $metodo,
        ]);
    }

    private function emetti(Quota $quota, ?array $pagante = null): Ricevuta
    {
        $ricevuta = app(RicevutaService::class)->emettiPerQuota($quota, $pagante);
        $this->assertNotNull($ricevuta);

        return $ricevuta->refresh();
    }

    private function html(Ricevuta $ricevuta): string
    {
        $dati = null;
        View::composer('email-conferme.ricevuta-pdf', function ($view) use (&$dati): void {
            $dati ??= $view->getData();
        });
        app(RicevutaService::class)->pdfContent($ricevuta->fresh());
        $this->assertIsArray($dati);

        return view('email-conferme.ricevuta-pdf', $dati)->render();
    }

    public function test_un_bambino_di_10_anni_con_bonifico_riceve_la_nota(): void
    {
        $ricevuta = $this->emetti($this->quotaPagata($this->socio('2016-05-01', ['codice_fiscale' => 'BNCLCU16E01H501L'])));

        $this->assertSame('Spesa sostenuta da Luca Bianchi per Luca Bianchi (C.F. BNCLCU16E01H501L): € 120,00 nel 2026.', $ricevuta->nota_fiscale);
        $this->assertSame('istituzionale', $ricevuta->natura);
        $this->assertStringContainsString('class="nota-fiscale">Spesa sostenuta da Luca Bianchi', $this->html($ricevuta));
    }

    public function test_contanti_maggiorenne_categoria_esclusa_o_nota_spenta_non_hanno_la_nota(): void
    {
        $this->assertNull($this->emetti($this->quotaPagata($this->socio(), 'contanti'))->nota_fiscale, 'contanti esclusi di default');
        $this->assertNull($this->emetti($this->quotaPagata($this->socio('2007-05-01')))->nota_fiscale, '19 anni');
        $this->assertNull($this->emetti($this->quotaPagata($this->socio('2022-01-01')))->nota_fiscale, '4 anni');
        $this->assertNull($this->emetti($this->quotaPagata($this->socio(), 'bonifico', ['categoria' => Quota::CATEGORIA_ASSOCIATIVA]))->nota_fiscale, 'quota associativa');
        $this->assertNull($this->emetti($this->quotaPagata($this->socio('2016-05-01', ['data_nascita' => null])))->nota_fiscale, 'senza data di nascita');

        $this->associazione->asdFisco()->aggiorna(['detrazione_attiva' => false]);
        $this->assertNull($this->emetti($this->quotaPagata($this->socio()))->nota_fiscale, 'nota spenta');

        $this->associazione->asdFisco()->aggiorna(['detrazione_attiva' => true, 'detrazione_testo' => '']);
        $this->assertNull($this->emetti($this->quotaPagata($this->socio()))->nota_fiscale, 'testo vuoto');
    }

    public function test_eta_alla_data_del_pagamento_e_limiti_inclusi(): void
    {
        // 18 anni compiuti il giorno prima del pagamento: ancora nella fascia 5-18
        $this->assertNotNull($this->emetti($this->quotaPagata($this->socio('2008-11-04')))->nota_fiscale);
        // 19 anni compiuti il giorno del pagamento (oggi ne ha 19 per tutti e due)
        $this->assertNull($this->emetti($this->quotaPagata($this->socio('2007-11-05')))->nota_fiscale);
        // Pagata quando aveva 18 anni, emessa dopo il compleanno: conta il pagamento
        $this->assertNotNull($this->emetti($this->quotaPagata($this->socio('2007-11-08'), 'bonifico', ['data_pagamento' => '2025-12-01']))->nota_fiscale);
    }

    public function test_metodi_e_categorie_configurabili(): void
    {
        $this->associazione->asdFisco()->aggiorna(['detrazione_metodi_esclusi' => [], 'detrazione_categorie' => [Quota::CATEGORIA_CENTRO_ESTIVO]]);

        $this->assertNull($this->emetti($this->quotaPagata($this->socio(), 'contanti'))->nota_fiscale);
        $this->assertNotNull($this->emetti($this->quotaPagata($this->socio(), 'contanti', ['categoria' => Quota::CATEGORIA_CENTRO_ESTIVO]))->nota_fiscale);
    }

    public function test_la_nota_e_un_istantanea(): void
    {
        $ricevuta = $this->emetti($this->quotaPagata($this->socio()));

        $this->associazione->asdFisco()->aggiorna(['detrazione_testo' => 'Testo nuovo {importo}', 'ricevuta_piede' => 'Piede nuovo']);
        $this->associazione->asdFisco()->aggiorna(['detrazione_attiva' => false]);

        $html = $this->html($ricevuta);
        $this->assertStringContainsString('Spesa sostenuta da Luca Bianchi', $html);
        $this->assertStringNotContainsString('Testo nuovo', $html);
        $this->assertStringNotContainsString('Piede nuovo', $html);
        $this->assertSame(AsdFiscoSettings::PIEDE_PREDEFINITO, $ricevuta->fresh()->piede);
    }

    public function test_il_pagante_di_un_minorenne_e_il_tutore(): void
    {
        $socio = $this->socio('2016-05-01', ['tutore_nome' => 'Anna Bianchi', 'tutore_codice_fiscale' => 'BNCNNA80A41H501R']);

        $ricevuta = $this->emetti($this->quotaPagata($socio));

        $this->assertSame('Anna Bianchi', $ricevuta->pagante_nome);
        $this->assertSame('BNCNNA80A41H501R', $ricevuta->pagante_codice_fiscale);
        $this->assertStringStartsWith('Spesa sostenuta da Anna Bianchi per Luca Bianchi', (string) $ricevuta->nota_fiscale);
        $html = $this->html($ricevuta);
        $this->assertStringContainsString('Pagamento effettuato da <strong>Anna Bianchi</strong> &mdash; C.F. BNCNNA80A41H501R.', $html);
        $this->assertSame('Anna Bianchi', $ricevuta->datiStampa(null, null)['pagante']);
    }

    public function test_senza_tutore_vale_chi_ha_firmato_il_modulo_come_tutore(): void
    {
        $socio = $this->socio();
        FirmaModulo::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $socio->id,
            'firmatario_nome' => 'Marco Bianchi',
            'in_qualita_di' => FirmaModulo::IN_QUALITA_TUTORE,
            'origine' => 'preiscrizione',
            'ip' => '127.0.0.1',
            'user_agent' => 'test',
            'testo_hash' => str_repeat('a', 64),
            'firmata_at' => now(),
        ]);

        $ricevuta = $this->emetti($this->quotaPagata($socio));

        $this->assertSame('Marco Bianchi', $ricevuta->pagante_nome);
        $this->assertNull($ricevuta->pagante_codice_fiscale);
    }

    public function test_un_maggiorenne_senza_pagante_indicato_non_ha_pagante(): void
    {
        $socio = $this->socio('1990-01-01', ['tutore_nome' => 'Vecchio Tutore']);

        $this->assertNull($this->emetti($this->quotaPagata($socio))->pagante_nome);
    }

    public function test_il_pagante_indicato_nel_pagamento_va_sulla_ricevuta(): void
    {
        $socio = $this->socio('2016-05-01', ['tutore_nome' => 'Anna Bianchi']);
        $quota = $this->quotaPagata($socio, 'bonifico', ['data_pagamento' => null, 'metodo_pagamento' => null]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('quote.pagamento', $quota), [
                'payment_method' => 'bonifico',
                'payment_date' => '2026-11-09',
                'pagante_nome' => 'Paolo Bianchi',
                'pagante_codice_fiscale' => 'bncpla75c10h501i',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('quote.index'));

        $ricevuta = Ricevuta::query()->withoutGlobalScopes()->where('quota_id', $quota->id)->firstOrFail();
        $this->assertSame('Paolo Bianchi', $ricevuta->pagante_nome);
        $this->assertSame('BNCPLA75C10H501I', $ricevuta->pagante_codice_fiscale);
    }

    public function test_il_codice_fiscale_del_pagante_viene_validato(): void
    {
        $quota = $this->quotaPagata($this->socio(), 'bonifico', ['data_pagamento' => null, 'metodo_pagamento' => null]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('quote.pagamento', $quota), [
                'payment_method' => 'bonifico',
                'payment_date' => '2026-11-09',
                'pagante_nome' => 'Paolo Bianchi',
                'pagante_codice_fiscale' => 'BNCPLA75C10H501U',
            ])
            ->assertSessionHasErrors('pagante_codice_fiscale');

        $this->assertNull($quota->fresh()->data_pagamento);
    }

    public function test_la_modale_propone_il_tutore_del_minorenne(): void
    {
        $socio = $this->socio('2016-05-01', ['tutore_nome' => 'Anna Bianchi', 'tutore_codice_fiscale' => 'BNCNNA80A41H501R']);
        $this->quotaPagata($socio, 'bonifico', ['data_pagamento' => null, 'metodo_pagamento' => null]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('quote.index'))
            ->assertOk()
            ->assertSee('name="pagante_nome"', false)
            ->assertSee('&quot;pagante_nome&quot;:&quot;Anna Bianchi&quot;', false)
            ->assertSee('&quot;pagante_codice_fiscale&quot;:&quot;BNCNNA80A41H501R&quot;', false);
    }

    public function test_con_la_modalita_spenta_niente_dati_fiscali_ne_pagante(): void
    {
        $socio = $this->socio('2016-05-01', ['tutore_nome' => 'Anna Bianchi']);
        $quota = $this->quotaPagata($socio, 'bonifico', ['data_pagamento' => null, 'metodo_pagamento' => null]);
        $this->associazione->asd()->aggiorna(['attiva' => false]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('quote.index'))
            ->assertOk()
            ->assertDontSee('name="pagante_nome"', false)
            ->assertDontSee('pagante_nome&quot;', false);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('quote.pagamento', $quota), [
                'payment_method' => 'bonifico',
                'payment_date' => '2026-11-09',
                'pagante_nome' => 'Paolo Bianchi',
            ])->assertSessionHasNoErrors();

        $ricevuta = Ricevuta::query()->withoutGlobalScopes()->where('quota_id', $quota->id)->firstOrFail();
        foreach (['natura', 'aliquota_iva', 'imponibile', 'imposta', 'nota_fiscale', 'piede', 'pagante_nome', 'pagante_codice_fiscale'] as $campo) {
            $this->assertNull($ricevuta->getAttribute($campo), $campo);
        }
        $this->assertStringNotContainsString('Pagamento effettuato da', $this->html($ricevuta));
    }
}

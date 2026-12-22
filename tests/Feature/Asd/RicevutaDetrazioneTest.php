<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\FirmaModulo;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use App\Services\Asd\NotaFiscaleRicevuta;
use App\Services\Pagamenti\RicevutaService;
use App\Settings\AsdFiscoSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Spatie\Activitylog\Models\Activity;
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

    private int $soci = 0;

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
        // Codice fiscale diverso per ogni socio (unico per associazione):
        // senza, la nota che lo usa resta in attesa
        $this->soci++;

        return Socio::factory()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Luca',
            'cognome' => 'Bianchi',
            'codice_fiscale' => sprintf('BNCLCU16E01H%03dZ', $this->soci),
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

    public function test_contanti_esclusi_anche_con_le_impostazioni_salvate_nella_versione_precedente(): void
    {
        $this->assertNull($this->emetti($this->quotaPagata($this->socio(), 'contanti'))->nota_fiscale);

        $this->associazione->asdFisco()->aggiorna(['detrazione_metodi_esclusi' => []]);
        $this->assertNull($this->emetti($this->quotaPagata($this->socio(), 'contanti'))->nota_fiscale);
        $this->assertNotNull($this->emetti($this->quotaPagata($this->socio(), 'bonifico'))->nota_fiscale);
    }

    public function test_non_completa_una_nota_in_attesa_per_una_ricevuta_in_contanti(): void
    {
        $socio = $this->socio('2016-05-01', ['codice_fiscale' => 'BNCLCU16E01H501L']);
        $ricevuta = $this->emetti($this->quotaPagata($socio, 'contanti'));
        $ricevuta->update(['detrazione_in_attesa' => 'Spesa sostenuta da {codice_fiscale}.']);

        $this->assertSame([], app(NotaFiscaleRicevuta::class)->completaDetrazione($ricevuta));
        $this->assertNull($ricevuta->fresh()->nota_fiscale);
        $this->assertNotNull($ricevuta->fresh()->detrazione_in_attesa);
    }

    public function test_maggiorenne_categoria_esclusa_o_nota_spenta_non_hanno_la_nota(): void
    {
        $this->assertNull($this->emetti($this->quotaPagata($this->socio('2006-05-01')))->nota_fiscale, '20 anni nell\'anno');
        $this->assertNull($this->emetti($this->quotaPagata($this->socio('2022-01-01')))->nota_fiscale, '4 anni');
        $this->assertNull($this->emetti($this->quotaPagata($this->socio(), 'bonifico', ['categoria' => Quota::CATEGORIA_ASSOCIATIVA]))->nota_fiscale, 'quota associativa');
        $this->assertNull($this->emetti($this->quotaPagata($this->socio('2016-05-01', ['data_nascita' => null])))->nota_fiscale, 'senza data di nascita');

        $this->associazione->asdFisco()->aggiorna(['detrazione_attiva' => false]);
        $this->assertNull($this->emetti($this->quotaPagata($this->socio()))->nota_fiscale, 'nota spenta');

        $this->associazione->asdFisco()->aggiorna(['detrazione_attiva' => true, 'detrazione_testo' => '']);
        $this->assertStringStartsWith("Ai fini della detrazione prevista dall'art. 15", (string) $this->emetti($this->quotaPagata($this->socio()))->nota_fiscale, 'testo vuoto: quello proposto');
    }

    public function test_eta_alla_data_del_pagamento_e_limiti_inclusi(): void
    {
        // 18 anni compiuti il giorno prima del pagamento: ancora nella fascia 5-18
        $this->assertNotNull($this->emetti($this->quotaPagata($this->socio('2008-11-04')))->nota_fiscale);
        // 19 anni compiuti il giorno del pagamento: 18 per una parte dell'anno, dentro
        $this->assertNotNull($this->emetti($this->quotaPagata($this->socio('2007-11-05')))->nota_fiscale);
        // 20 anni nell'anno del pagamento: fuori
        $this->assertNull($this->emetti($this->quotaPagata($this->socio('2006-01-05')))->nota_fiscale);
        // Pagata quando aveva 18 anni, emessa dopo il compleanno: conta il pagamento
        $this->assertNotNull($this->emetti($this->quotaPagata($this->socio('2007-11-08'), 'bonifico', ['data_pagamento' => '2025-12-01']))->nota_fiscale);
    }

    public function test_metodi_e_categorie_configurabili(): void
    {
        $this->associazione->asdFisco()->aggiorna(['detrazione_metodi_esclusi' => ['carta'], 'detrazione_categorie' => [Quota::CATEGORIA_CENTRO_ESTIVO]]);

        $this->assertNull($this->emetti($this->quotaPagata($this->socio(), 'bonifico'))->nota_fiscale);
        $this->assertNull($this->emetti($this->quotaPagata($this->socio(), 'carta', ['categoria' => Quota::CATEGORIA_CENTRO_ESTIVO]))->nota_fiscale);
        $this->assertNotNull($this->emetti($this->quotaPagata($this->socio(), 'bonifico', ['categoria' => Quota::CATEGORIA_CENTRO_ESTIVO]))->nota_fiscale);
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

    /**
     * Circolare AdE 34/E/2008: conta l'anno del pagamento meno l'anno di
     * nascita, non l'età esatta alla data del pagamento.
     */
    public function test_eta_per_anno_di_imposta_non_alla_data_del_pagamento(): void
    {
        // Compie 5 anni a dicembre, paga a settembre (oggi ne ha 4): dentro
        $this->assertNotNull($this->emetti($this->quotaPagata($this->socio('2021-12-20'), 'bonifico', ['data_pagamento' => '2026-09-15']))->nota_fiscale);
        // Compie 19 anni a gennaio, paga a settembre (ne ha già 19): 18 per una parte dell'anno, dentro
        $this->assertNotNull($this->emetti($this->quotaPagata($this->socio('2007-01-10'), 'bonifico', ['data_pagamento' => '2026-09-15']))->nota_fiscale);
        // Compie 20 anni nell'anno: fuori
        $this->assertNull($this->emetti($this->quotaPagata($this->socio('2006-12-20'), 'bonifico', ['data_pagamento' => '2026-09-15']))->nota_fiscale);
        // Compie 4 anni nell'anno: fuori
        $this->assertNull($this->emetti($this->quotaPagata($this->socio('2022-12-31'), 'bonifico', ['data_pagamento' => '2026-01-10']))->nota_fiscale);
    }

    /**
     * Testo proposto (DM 28/03/2007): praticante con data di nascita e codice
     * fiscale, chi paga con il codice fiscale, attività, importo e data.
     */
    public function test_testo_proposto_con_attivita_data_di_nascita_e_pagante(): void
    {
        $this->associazione->asdFisco()->aggiorna(['detrazione_testo' => '', 'detrazione_attivita' => 'Corsi di nuoto']);
        $socio = $this->socio('2016-05-01', ['codice_fiscale' => 'BNCLCU16E01H501L', 'tutore_nome' => 'Anna Bianchi', 'tutore_codice_fiscale' => 'BNCNNA80A41H501R']);
        TesseramentoSportivo::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'ente_nome' => 'UISP',
            'disciplina' => 'Pallanuoto', 'qualifica_sportiva' => 'atleta', 'stagione' => 2026,
        ]);
        TesseramentoSportivo::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'ente_nome' => 'UISP',
            'disciplina' => 'Atletica', 'qualifica_sportiva' => 'atleta', 'stagione' => 2025,
        ]);

        $nota = (string) $this->emetti($this->quotaPagata($socio))->nota_fiscale;

        $this->assertStringContainsString('lettera i-quinquies', $nota);
        $this->assertStringContainsString('la somma di € 120,00 è stata versata il 05/11/2026', $nota);
        $this->assertStringContainsString('di Luca Bianchi, nato/a il 01/05/2016, codice fiscale BNCLCU16E01H501L.', $nota);
        $this->assertStringContainsString('Attività sportiva praticata: Pallanuoto.', $nota);
        $this->assertStringContainsString('effettuato da Anna Bianchi, codice fiscale BNCNNA80A41H501R.', $nota);
        $this->assertStringNotContainsString('{', $nota);

        // Senza tesseramenti sportivi nella stagione: l'attività delle impostazioni
        $altro = (string) $this->emetti($this->quotaPagata($this->socio('2015-03-03', ['tutore_nome' => 'Marco Rossi', 'tutore_codice_fiscale' => 'RSSMRC80A01H501U'])))->nota_fiscale;
        $this->assertStringContainsString('Attività sportiva praticata: Corsi di nuoto.', $altro);
    }

    /**
     * Manca il codice fiscale chiesto dal testo: niente nota con il dato
     * vuoto. Il download dell'admin si ferma con l'avviso; completata la
     * scheda, la nota si aggiunge con il testo dell'emissione.
     */
    public function test_senza_codice_fiscale_la_nota_resta_in_attesa_e_il_download_si_ferma(): void
    {
        $socio = $this->socio('2016-05-01', ['codice_fiscale' => null]);
        $quota = $this->quotaPagata($socio);
        $ricevuta = $this->emetti($quota);

        $this->assertNull($ricevuta->nota_fiscale);
        $this->assertSame('Spesa sostenuta da Luca Bianchi per Luca Bianchi (C.F. {codice_fiscale}): € 120,00 nel 2026.', $ricevuta->detrazione_in_attesa);
        $this->assertStringNotContainsString('Spesa sostenuta', $this->html($ricevuta), 'Aree riservate ed email: senza nota');

        $admin = $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $admin->get(route('quote.ricevuta', $quota))
            ->assertRedirect(route('soci.show', $socio))
            ->assertSessionHas('avviso_detrazione');
        $this->assertStringContainsString('manca il codice fiscale del socio', (string) session('avviso_detrazione')['testo']);
        $admin->get(route('soci.show', $socio))
            ->assertSee('data-avviso-detrazione', false)
            ->assertSee('Scarica la ricevuta senza la nota');

        // Si può scaricare senza la nota, che resta in attesa
        $admin->get(route('quote.ricevuta', ['quota' => $quota, 'senza_detrazione' => 1]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertNotNull($ricevuta->fresh()->detrazione_in_attesa);

        // Il testo cambiato dopo l'emissione non tocca la nota in attesa
        $this->associazione->asdFisco()->aggiorna(['detrazione_testo' => 'Testo nuovo {codice_fiscale}']);
        $socio->update(['codice_fiscale' => 'BNCLCU16E01H501L']);

        $admin->get(route('quote.ricevuta', $quota))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $ricevuta->refresh();
        $this->assertNull($ricevuta->detrazione_in_attesa);
        $this->assertSame('Spesa sostenuta da Luca Bianchi per Luca Bianchi (C.F. BNCLCU16E01H501L): € 120,00 nel 2026.', $ricevuta->nota_fiscale);
        $this->assertSame('BNCLCU16E01H501L', $ricevuta->intestatario_codice_fiscale);

        // Completata, non cambia più
        $socio->update(['codice_fiscale' => 'BNCLCU16E01H501X']);
        $this->html($ricevuta);
        $this->assertStringContainsString('BNCLCU16E01H501L', (string) $ricevuta->fresh()->nota_fiscale);
    }

    public function test_senza_codice_fiscale_del_tutore_che_paga_la_nota_resta_in_attesa(): void
    {
        $this->associazione->asdFisco()->aggiorna(['detrazione_testo' => 'Pagato da {pagante} (C.F. {codice_fiscale_pagante}) per {intestatario}.']);
        $socio = $this->socio('2016-05-01', ['tutore_nome' => 'Anna Bianchi']);
        $quota = $this->quotaPagata($socio);
        $ricevuta = $this->emetti($quota);

        $this->assertNull($ricevuta->nota_fiscale);
        $this->assertNotNull($ricevuta->detrazione_in_attesa);

        $admin = $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $admin->get(route('quote.ricevuta', $quota))->assertRedirect(route('soci.show', $socio));
        $this->assertStringContainsString('il codice fiscale di chi ha pagato (Anna Bianchi)', (string) session('avviso_detrazione')['testo']);

        $socio->update(['tutore_codice_fiscale' => 'BNCNNA80A41H501R']);
        $admin->get(route('quote.ricevuta', $quota))->assertOk();

        $ricevuta->refresh();
        $this->assertSame('Pagato da Anna Bianchi (C.F. BNCNNA80A41H501R) per Luca Bianchi.', $ricevuta->nota_fiscale);
        $this->assertSame('BNCNNA80A41H501R', $ricevuta->pagante_codice_fiscale);
    }

    public function test_un_testo_senza_codici_fiscali_non_resta_in_attesa(): void
    {
        $this->associazione->asdFisco()->aggiorna(['detrazione_testo' => 'Spesa per {intestatario}.']);
        $ricevuta = $this->emetti($this->quotaPagata($this->socio('2016-05-01', ['codice_fiscale' => null])));

        $this->assertSame('Spesa per Luca Bianchi.', $ricevuta->nota_fiscale);
        $this->assertNull($ricevuta->detrazione_in_attesa);
    }

    /**
     * Pagante scritto all'incasso senza codice fiscale: aggiunto poi come
     * tutore nella scheda (nome con maiuscole e spazi diversi), la nota si
     * completa con il codice fiscale del tutore. Il completamento resta nel
     * registro attività della ricevuta.
     */
    public function test_pagante_scritto_all_incasso_si_completa_con_il_tutore_della_scheda(): void
    {
        $this->associazione->asdFisco()->aggiorna(['detrazione_testo' => 'Pagato da {pagante} (C.F. {codice_fiscale_pagante}).']);
        $socio = $this->socio();
        $quota = $this->quotaPagata($socio, 'bonifico', ['pagante_nome' => 'Anna Bianchi', 'pagante_codice_fiscale' => null]);
        $ricevuta = $this->emetti($quota);
        $this->assertNotNull($ricevuta->detrazione_in_attesa);

        $admin = $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $admin->get(route('quote.ricevuta', $quota))->assertRedirect(route('soci.show', $socio));
        $testo = (string) session('avviso_detrazione')['testo'];
        $this->assertStringContainsString('«Codice fiscale del tutore»', $testo);
        $this->assertStringContainsString('va mandata di nuovo', $testo);

        $socio->update(['tutore_nome' => '  anna   BIANCHI ', 'tutore_codice_fiscale' => 'BNCNNA80A41H501R']);
        $admin->get(route('quote.ricevuta', $quota))->assertOk();

        $ricevuta->refresh();
        $this->assertNull($ricevuta->detrazione_in_attesa);
        $this->assertSame('Pagato da Anna Bianchi (C.F. BNCNNA80A41H501R).', $ricevuta->nota_fiscale);

        $log = Activity::query()->where('subject_type', $ricevuta->getMorphClass())->where('subject_id', $ricevuta->id)
            ->where('event', 'detrazione_completata')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->admin->id, $log->causer_id);
        $this->assertSame('Pagato da Anna Bianchi (C.F. BNCNNA80A41H501R).', $log->properties['nota_aggiunta']);
        $this->assertStringContainsString('le copie inviate o scaricate prima non la riportano', (string) $log->description);
    }

    /**
     * Modalità o nota per la detrazione spente: la nota in attesa resta
     * ferma, niente avviso e niente completamento.
     */
    public function test_con_la_funzione_spenta_la_nota_in_attesa_resta_ferma(): void
    {
        $socio = $this->socio('2016-05-01', ['codice_fiscale' => null]);
        $quota = $this->quotaPagata($socio);
        $ricevuta = $this->emetti($quota);
        $this->assertNotNull($ricevuta->detrazione_in_attesa);
        $socio->update(['codice_fiscale' => 'BNCLCU16E01H501L']);
        $admin = $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $this->associazione->asdFisco()->aggiorna(['detrazione_attiva' => false]);
        $admin->get(route('quote.ricevuta', $quota))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertNotNull($ricevuta->fresh()->detrazione_in_attesa);
        $this->assertNull($ricevuta->fresh()->nota_fiscale);

        $this->associazione->asdFisco()->aggiorna(['detrazione_attiva' => true]);
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $admin->get(route('quote.ricevuta', $quota))->assertOk();
        $this->assertNotNull($ricevuta->fresh()->detrazione_in_attesa);

        // Senza codice fiscale e con la funzione spenta: nessun avviso
        $socio->update(['codice_fiscale' => null]);
        $admin->get(route('quote.ricevuta', $quota))->assertOk()->assertSessionMissing('avviso_detrazione');
    }

    /**
     * Pagante scritto all'incasso senza codice fiscale e non tutore (uno
     * zio): l'avviso porta alla pagina che lo inserisce, con lo stesso
     * permesso della modifica della quota.
     */
    public function test_il_codice_fiscale_di_un_pagante_non_tutore_si_inserisce_dalla_ricevuta(): void
    {
        $this->associazione->asdFisco()->aggiorna(['detrazione_testo' => 'Pagato da {pagante} (C.F. {codice_fiscale_pagante}) per {intestatario} (C.F. {codice_fiscale}).']);
        $socio = $this->socio();
        $quota = $this->quotaPagata($socio, 'bonifico', ['pagante_nome' => 'Mario Bianchi', 'pagante_codice_fiscale' => null]);
        $ricevuta = $this->emetti($quota);

        $admin = $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $admin->get(route('quote.ricevuta', $quota))->assertRedirect(route('soci.show', $socio));
        $this->assertSame(route('quote.ricevuta.pagante', $quota), session('avviso_detrazione')['url_pagante']);

        $admin->get(route('quote.ricevuta.pagante', $quota))->assertOk()
            ->assertSee('data-pagante-ricevuta', false)->assertSee('Mario Bianchi');
        $admin->put(route('quote.ricevuta.pagante.update', $quota), ['pagante_codice_fiscale' => 'BNCMRA70A01H501X'])
            ->assertSessionHasErrors('pagante_codice_fiscale');
        $this->assertNotNull($ricevuta->fresh()->detrazione_in_attesa);

        $admin->put(route('quote.ricevuta.pagante.update', $quota), ['pagante_codice_fiscale' => 'bncpla75c10h501i'])
            ->assertRedirect(route('soci.show', $socio))
            ->assertSessionHas('success');

        $ricevuta->refresh();
        $this->assertNull($ricevuta->detrazione_in_attesa);
        $this->assertSame('BNCPLA75C10H501I', $ricevuta->pagante_codice_fiscale);
        $this->assertStringContainsString('Pagato da Mario Bianchi (C.F. BNCPLA75C10H501I)', (string) $ricevuta->nota_fiscale);
        $this->assertSame('BNCPLA75C10H501I', $quota->fresh()->pagante_codice_fiscale);
        $this->assertTrue(Activity::query()->where('subject_id', $ricevuta->id)->where('event', 'pagante_codice_fiscale')->where('causer_id', $this->admin->id)->exists());

        // Niente più in attesa: la pagina non serve più
        $admin->get(route('quote.ricevuta.pagante', $quota))->assertNotFound();
    }

    public function test_la_pagina_del_pagante_e_dell_associazione_e_della_modalita(): void
    {
        $this->associazione->asdFisco()->aggiorna(['detrazione_testo' => 'Pagato da {pagante} (C.F. {codice_fiscale_pagante}).']);
        $quota = $this->quotaPagata($this->socio(), 'bonifico', ['pagante_nome' => 'Mario Bianchi', 'pagante_codice_fiscale' => null]);
        $this->emetti($quota);

        $altra = Associazione::factory()->create();
        $this->attivaAsd($altra);
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->assignRole('admin_associazione');
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id])
            ->put(route('quote.ricevuta.pagante.update', $quota), ['pagante_codice_fiscale' => 'BNCPLA75C10H501I'])
            ->assertNotFound();

        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('quote.ricevuta.pagante', $quota))->assertNotFound();
    }

    /**
     * Due richieste insieme: chi trova la nota già completata dall'altra
     * stampa comunque la ricevuta aggiornata.
     */
    public function test_un_istanza_vecchia_della_ricevuta_si_aggiorna_dopo_il_completamento(): void
    {
        $socio = $this->socio('2016-05-01', ['codice_fiscale' => null]);
        $ricevuta = $this->emetti($this->quotaPagata($socio));
        $vecchia = Ricevuta::query()->withoutGlobalScopes()->findOrFail($ricevuta->id);
        $socio->update(['codice_fiscale' => 'BNCLCU16E01H501L']);

        $this->assertSame([], app(NotaFiscaleRicevuta::class)->completaDetrazione($ricevuta));
        $this->assertNotNull($vecchia->detrazione_in_attesa);

        $this->assertSame([], app(NotaFiscaleRicevuta::class)->completaDetrazione($vecchia));
        $this->assertNull($vecchia->detrazione_in_attesa);
        $this->assertStringContainsString('BNCLCU16E01H501L', (string) $vecchia->nota_fiscale);
    }

    /**
     * Quota spostata a un altro socio dopo l'emissione: la nota non si
     * completa con il codice fiscale dell'altro socio.
     */
    public function test_una_quota_riassegnata_non_completa_la_nota_con_un_altro_socio(): void
    {
        $socio = $this->socio('2016-05-01', ['codice_fiscale' => null]);
        $quota = $this->quotaPagata($socio);
        $ricevuta = $this->emetti($quota);
        $this->assertSame($socio->id, $ricevuta->socio_id);

        $altro = $this->socio('2015-02-02', ['nome' => 'Paolo', 'cognome' => 'Verdi', 'codice_fiscale' => 'VRDPLA15B02H501X']);
        $quota->update(['socio_id' => $altro->id]);

        $fisco = app(NotaFiscaleRicevuta::class);
        $this->assertNotSame([], $fisco->completaDetrazione($ricevuta->fresh()));
        $this->assertNotNull($ricevuta->fresh()->detrazione_in_attesa);

        // Ricevuta emessa prima del socio salvato: confronto con l'istantanea
        $ricevuta->forceFill(['socio_id' => null])->save();
        $mancanti = $fisco->completaDetrazione($ricevuta->fresh());
        $this->assertStringContainsString('spostata a un altro socio', implode(' ', $mancanti));
        $this->assertNull($ricevuta->fresh()->nota_fiscale);

        // Il socio dell'emissione completa la scheda: la nota usa i suoi dati
        $ricevuta->forceFill(['socio_id' => $socio->id])->save();
        $socio->update(['codice_fiscale' => 'BNCLCU16E01H501L']);
        $this->assertSame([], $fisco->completaDetrazione($ricevuta->fresh()));
        $this->assertStringContainsString('BNCLCU16E01H501L', (string) $ricevuta->fresh()->nota_fiscale);
    }
}

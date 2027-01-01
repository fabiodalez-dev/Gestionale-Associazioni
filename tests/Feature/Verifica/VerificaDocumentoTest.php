<?php

namespace Tests\Feature\Verifica;

use App\Models\DocumentoVerificabile;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Services\Pagamenti\RicevutaService;
use App\Services\Verifica\DocumentoVerificaService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/**
 * Verifica pubblica di ricevute e attestati di volontariato con il codice
 * stampato sul PDF (#77): stati valido, annullato e non trovato, niente
 * dati personali oltre al nominativo abbreviato, noindex.
 */
class VerificaDocumentoTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        Notification::fake();

        $this->socio = $this->creaSocio([
            'nome' => 'Mario',
            'cognome' => 'Rossignoli',
            'codice_fiscale' => 'RSSMRA80A01H501U',
        ]);
    }

    private function servizio(): DocumentoVerificaService
    {
        return app(DocumentoVerificaService::class);
    }

    private function quotaPagata(): Quota
    {
        return $this->creaQuota($this->socio, [
            'anno' => 2026,
            'importo' => 35,
            'data_pagamento' => '2026-03-10',
            'metodo_pagamento' => 'bonifico',
        ]);
    }

    private function emettiRicevuta(Quota $quota): Ricevuta
    {
        $ricevuta = app(RicevutaService::class)->emettiPerQuota($quota);
        $this->assertNotNull($ricevuta);

        return $ricevuta;
    }

    private function codiceRicevuta(Ricevuta $ricevuta): DocumentoVerificabile
    {
        $documento = DocumentoVerificabile::allTenants()
            ->where('origine_type', $ricevuta->getMorphClass())
            ->where('origine_id', $ricevuta->id)
            ->first();
        $this->assertNotNull($documento, 'Codice di verifica non creato con la ricevuta');

        return $documento;
    }

    private function oreVolontariato(float $ore): void
    {
        $turno = Turno::factory()->create([
            'associazione_id' => $this->associazione->id,
            'data' => OraItaliana::oggi()->toDateString(),
        ]);
        TurnoAssegnazione::factory()->confermata()->create([
            'associazione_id' => $this->associazione->id,
            'turno_id' => $turno->id,
            'socio_id' => $this->socio->id,
            'ore_effettive' => $ore,
        ]);
    }

    private function attestato(): DocumentoVerificabile
    {
        $this->actingAs($this->admin)
            ->get(route('registro-ore.attestato', [$this->socio, 'anno' => OraItaliana::oggi()->year]))
            ->assertOk();

        return DocumentoVerificabile::allTenants()
            ->where('tipo', DocumentoVerificabile::TIPO_ATTESTATO_VOLONTARIATO)
            ->whereNull('annullato_at')
            ->latest()
            ->firstOrFail();
    }

    // ---- Formato del codice ----

    public function test_codice_di_12_caratteri_crockford_mostrato_a_gruppi_di_quattro(): void
    {
        $documento = $this->codiceRicevuta($this->emettiRicevuta($this->quotaPagata()));

        $this->assertMatchesRegularExpression('/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{12}$/', $documento->codice);
        $this->assertMatchesRegularExpression('/^[0-9A-Z]{4}-[0-9A-Z]{4}-[0-9A-Z]{4}$/', $documento->codice_formattato);
        $this->assertSame($documento->codice, str_replace('-', '', $documento->codice_formattato));
    }

    public function test_due_emissioni_producono_codici_diversi(): void
    {
        $primo = $this->codiceRicevuta($this->emettiRicevuta($this->quotaPagata()));
        $secondo = $this->codiceRicevuta($this->emettiRicevuta($this->quotaPagata()));

        $this->assertNotSame($primo->codice, $secondo->codice);

        $codici = collect(range(1, 200))->map(fn () => DocumentoVerificaService::generaCodice());
        $this->assertCount(200, $codici->unique());
    }

    public function test_la_ricevuta_riusa_lo_stesso_codice_a_ogni_stampa(): void
    {
        $ricevuta = $this->emettiRicevuta($this->quotaPagata());
        $documento = $this->codiceRicevuta($ricevuta);

        app(RicevutaService::class)->pdfContent($ricevuta->fresh());
        app(RicevutaService::class)->emettiPerQuota($ricevuta->quota);

        $this->assertSame(1, DocumentoVerificabile::allTenants()->count());
        $this->assertSame($documento->codice, $this->codiceRicevuta($ricevuta)->codice);
    }

    public function test_normalizzazione_del_codice_digitato(): void
    {
        $this->assertSame('1100ABCDEFGH', DocumentoVerificaService::normalizza(' il-oo abcd-efgh '));
        $this->assertNull(DocumentoVerificaService::normalizza('ABCD-EFGH'));
        $this->assertNull(DocumentoVerificaService::normalizza('ABCD-EFGH-123U'));
        $this->assertNull(DocumentoVerificaService::normalizza('<script>xx</s'));
    }

    // ---- Ricevuta e attestato validi ----

    public function test_ricevuta_valida_con_il_solo_nominativo_abbreviato(): void
    {
        $ricevuta = $this->emettiRicevuta($this->quotaPagata());
        $documento = $this->codiceRicevuta($ricevuta);

        $pagina = $this->get('/verifica-documento/'.$documento->codice_formattato)
            ->assertOk()
            ->assertSee('Documento valido')
            ->assertSee('Mario R.')
            ->assertSee($ricevuta->numero.'/'.$ricevuta->anno)
            ->assertSee('35,00');
        $pagina->assertDontSee('Rossignoli');
        $pagina->assertDontSee('RSSMRA80A01H501U');

        $json = $this->getJson('/api/verifica-documento/'.$documento->codice)
            ->assertOk()
            ->assertJsonPath('stato', 'valido')
            ->assertJsonPath('documento.tipo', 'ricevuta')
            ->assertJsonPath('documento.intestatario', 'Mario R.')
            ->assertJsonPath('documento.importo', '35.00')
            ->assertJsonPath('documento.associazione', $this->associazione->nome);
        $this->assertStringNotContainsString('Rossignoli', $json->getContent());
        $this->assertStringNotContainsString('RSSMRA80A01H501U', $json->getContent());
    }

    public function test_il_pdf_della_ricevuta_riceve_codice_e_qr(): void
    {
        $ricevuta = $this->emettiRicevuta($this->quotaPagata());
        $dati = null;
        View::composer('email-conferme.ricevuta-pdf', function ($view) use (&$dati): void {
            $dati ??= $view->getData();
        });

        app(RicevutaService::class)->pdfContent($ricevuta->fresh());

        $this->assertInstanceOf(DocumentoVerificabile::class, $dati['verifica']);
        $this->assertStringStartsWith('data:image/', (string) $dati['qr']);
        $this->assertStringContainsString('/verifica-documento/'.$dati['verifica']->codice_formattato, (string) $dati['verificaUrl']);

        $html = view('email-conferme.ricevuta-pdf', $dati)->render();
        $this->assertStringContainsString($dati['verifica']->codice_formattato, $html);
    }

    public function test_anteprima_su_ricevuta_non_salvata_non_crea_codici(): void
    {
        $quota = $this->quotaPagata();
        $ricevuta = (new Ricevuta)->forceFill([
            'associazione_id' => $this->associazione->id, 'quota_id' => $quota->id,
            'numero' => 1, 'anno' => 2026, 'importo' => 35, 'emessa_at' => now(),
        ]);
        $ricevuta->setRelation('quota', $quota);

        app(RicevutaService::class)->pdfContent($ricevuta);

        $this->assertSame(0, DocumentoVerificabile::allTenants()->count());
    }

    public function test_attestato_valido_con_le_ore(): void
    {
        $this->oreVolontariato(6.5);
        $documento = $this->attestato();

        $this->assertSame('6.50', $documento->ore);
        $this->assertSame((string) OraItaliana::oggi()->year, $documento->riferimento);

        $this->getJson('/api/verifica-documento/'.strtolower($documento->codice_formattato))
            ->assertOk()
            ->assertJsonPath('stato', 'valido')
            ->assertJsonPath('documento.tipo', 'attestato_volontariato')
            ->assertJsonPath('documento.ore', '6.50')
            ->assertJsonPath('documento.intestatario', 'Mario R.');

        $this->get('/verifica-documento/'.$documento->codice)
            ->assertOk()
            ->assertSee('Attestato di volontariato')
            ->assertSee('6,5');
    }

    public function test_attestato_con_lo_stesso_totale_riusa_il_codice(): void
    {
        $this->oreVolontariato(4);
        $primo = $this->attestato();
        $secondo = $this->attestato();

        $this->assertSame($primo->codice, $secondo->codice);
        $this->assertSame(1, DocumentoVerificabile::allTenants()->count());
    }

    /**
     * Simula una richiesta parallela: alla prima insert del servizio, una
     * seconda chiamata (che non vede ancora la riga della prima) emette il
     * suo codice prima che la prima completi la propria insert.
     */
    private function richiestaParallela(callable $altraRichiesta): void
    {
        $giaPartita = false;

        DocumentoVerificabile::creating(function () use (&$giaPartita, $altraRichiesta): void {
            if ($giaPartita) {
                return;
            }
            $giaPartita = true;
            $altraRichiesta();
        });
    }

    public function test_due_prime_stampe_parallele_della_ricevuta_storica_danno_un_solo_codice(): void
    {
        $ricevuta = $this->emettiRicevuta($this->quotaPagata());
        // Ricevuta emessa prima della verifica: nessun codice finché non si stampa
        DocumentoVerificabile::allTenants()->delete();

        $altro = null;
        $this->richiestaParallela(function () use ($ricevuta, &$altro): void {
            $altro = $this->servizio()->perRicevuta($ricevuta);
        });

        $documento = $this->servizio()->perRicevuta($ricevuta);

        $this->assertSame(1, DocumentoVerificabile::allTenants()->count());
        $this->assertSame($altro->codice, $documento->codice);
    }

    public function test_due_attestati_paralleli_con_lo_stesso_totale_danno_un_solo_codice_valido(): void
    {
        $this->oreVolontariato(4);
        $anno = (int) OraItaliana::oggi()->year;

        $altro = null;
        $this->richiestaParallela(function () use ($anno, &$altro): void {
            $altro = $this->servizio()->perAttestatoVolontariato($this->socio, $anno, 4.0);
        });

        $documento = $this->servizio()->perAttestatoVolontariato($this->socio, $anno, 4.0);

        $this->assertSame(1, DocumentoVerificabile::allTenants()->whereNull('annullato_at')->count());
        $this->assertSame($altro->codice, $documento->codice);
    }

    public function test_attestato_parallelo_con_totale_diverso_viene_sostituito(): void
    {
        $anno = (int) OraItaliana::oggi()->year;

        // L'altra richiesta ha emesso per prima un attestato da 3 ore, questa
        // ne calcola 5: vince il totale di questa, l'altro risulta annullato
        $altro = null;
        $this->richiestaParallela(function () use ($anno, &$altro): void {
            $altro = $this->servizio()->perAttestatoVolontariato($this->socio, $anno, 3.0);
        });

        $documento = $this->servizio()->perAttestatoVolontariato($this->socio, $anno, 5.0);

        $this->assertSame('5.00', $documento->ore);
        $this->assertNotSame($altro->codice, $documento->codice);
        $this->assertNotNull($altro->fresh()->annullato_at);
        $this->assertSame(1, DocumentoVerificabile::allTenants()->whereNull('annullato_at')->count());
    }

    // ---- Annullamento ----

    public function test_annullato_dopo_la_cancellazione_della_quota(): void
    {
        $quota = $this->quotaPagata();
        $documento = $this->codiceRicevuta($this->emettiRicevuta($quota));

        $this->actingAs($this->admin)->delete(route('quote.destroy', $quota))->assertSessionHas('success');
        auth()->logout();

        $this->assertDatabaseMissing('ricevute', ['quota_id' => $quota->id]);

        $this->getJson('/api/verifica-documento/'.$documento->codice)
            ->assertOk()
            ->assertJsonPath('stato', 'annullato')
            ->assertJsonPath('documento.annullato_il', OraItaliana::oggi()->toDateString());

        $this->get('/verifica-documento/'.$documento->codice)->assertOk()->assertSee('Documento annullato');
    }

    public function test_annullati_dopo_l_eliminazione_definitiva_del_socio(): void
    {
        $ricevuta = $this->codiceRicevuta($this->emettiRicevuta($this->quotaPagata()));
        $this->oreVolontariato(3);
        $attestato = $this->attestato();

        $this->socio->forceDelete();

        $this->assertNotNull($ricevuta->fresh()->annullato_at);
        $this->assertNotNull($attestato->fresh()->annullato_at);
    }

    public function test_eliminazione_definitiva_fallita_non_annulla_i_codici(): void
    {
        $ricevuta = $this->codiceRicevuta($this->emettiRicevuta($this->quotaPagata()));
        $this->oreVolontariato(3);
        $attestato = $this->attestato();

        // Un altro listener fallisce dopo quello del modello: il DELETE non avviene
        Socio::forceDeleting(function (): void {
            throw new \RuntimeException('Eliminazione bloccata');
        });

        try {
            $this->socio->forceDelete();
            $this->fail('forceDelete doveva fallire');
        } catch (\RuntimeException $e) {
            $this->assertSame('Eliminazione bloccata', $e->getMessage());
        }

        $this->assertDatabaseHas('soci', ['id' => $this->socio->id]);
        $this->assertNull($ricevuta->fresh()->annullato_at);
        $this->assertNull($attestato->fresh()->annullato_at);
        $this->getJson('/api/verifica-documento/'.$ricevuta->codice)->assertJsonPath('stato', 'valido');
    }

    public function test_annullati_e_non_spariti_dopo_l_eliminazione_dell_associazione(): void
    {
        $ricevuta = $this->codiceRicevuta($this->emettiRicevuta($this->quotaPagata()));
        $this->oreVolontariato(3);
        $attestato = $this->attestato();

        $superAdmin = Utente::factory()->superAdmin()->create();
        $this->actingAs($superAdmin)
            ->delete(route('associazioni.destroy', $this->associazione), ['conferma_nome' => $this->associazione->nome])
            ->assertRedirect(route('associazioni.index'));
        auth()->logout();

        $this->assertDatabaseMissing('associazioni', ['id' => $this->associazione->id]);

        foreach ([$ricevuta, $attestato] as $documento) {
            $this->getJson('/api/verifica-documento/'.$documento->codice)
                ->assertOk()
                ->assertJsonPath('stato', 'annullato')
                ->assertJsonPath('documento.associazione', null)
                ->assertJsonPath('documento.intestatario', null)
                ->assertJsonPath('documento.annullato_il', OraItaliana::oggi()->toDateString());
        }

        $this->get('/verifica-documento/'.$ricevuta->codice)
            ->assertOk()
            ->assertSee('Documento annullato')
            ->assertDontSee('Mario R.');
    }

    public function test_documento_rimasto_senza_associazione_risulta_annullato(): void
    {
        // Eliminazione fuori dal controller: la FK SET NULL basta a non
        // lasciare il codice "valido"
        $documento = $this->codiceRicevuta($this->emettiRicevuta($this->quotaPagata()));
        DocumentoVerificabile::allTenants()->whereKey($documento->id)->update(['associazione_id' => null]);

        $this->getJson('/api/verifica-documento/'.$documento->codice)->assertJsonPath('stato', 'annullato');
    }

    public function test_riemissione_dell_attestato_con_totale_diverso_annulla_il_precedente(): void
    {
        $this->oreVolontariato(4);
        $primo = $this->attestato();

        $this->oreVolontariato(2);
        $secondo = $this->attestato();

        $this->assertNotSame($primo->codice, $secondo->codice);
        $this->assertSame('6.00', $secondo->ore);

        $this->getJson('/api/verifica-documento/'.$primo->codice)->assertJsonPath('stato', 'annullato');
        $this->getJson('/api/verifica-documento/'.$secondo->codice)->assertJsonPath('stato', 'valido');
    }

    // ---- Codici inesistenti o malformati ----

    public function test_codice_inesistente_o_malformato_risulta_non_trovato(): void
    {
        $this->getJson('/api/verifica-documento/ABCD-EFGH-JKMN')
            ->assertOk()
            ->assertExactJson(['stato' => 'non_trovato']);

        foreach (['xyz', 'ABCD-EFGH-123U', str_repeat('A', 200)] as $malformato) {
            $this->getJson('/api/verifica-documento/'.$malformato)
                ->assertOk()
                ->assertExactJson(['stato' => 'non_trovato']);
        }

        $this->get('/verifica-documento/xyz')->assertOk()->assertSee('Codice non trovato');
    }

    public function test_senza_codice_la_pagina_mostra_il_modulo_e_accetta_il_parametro(): void
    {
        $this->get('/verifica-documento')
            ->assertOk()
            ->assertSee('name="codice"', false);

        $documento = $this->codiceRicevuta($this->emettiRicevuta($this->quotaPagata()));

        $this->get('/verifica-documento?codice='.urlencode(strtolower($documento->codice_formattato)))
            ->assertOk()
            ->assertSee('Documento valido');
    }

    // ---- Indicizzazione ----

    public function test_noindex_nella_pagina_e_negli_header(): void
    {
        $documento = $this->codiceRicevuta($this->emettiRicevuta($this->quotaPagata()));

        $pagina = $this->get('/verifica-documento/'.$documento->codice);
        $pagina->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $pagina->assertSee('<meta name="robots" content="noindex, nofollow">', false);

        $this->get('/verifica-documento')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->getJson('/api/verifica-documento/'.$documento->codice)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}

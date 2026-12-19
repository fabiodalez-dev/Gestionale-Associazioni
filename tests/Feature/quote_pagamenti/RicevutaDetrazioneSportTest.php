<?php

namespace Tests\Feature\quote_pagamenti;

use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Services\Pagamenti\DetrazioneSportivaService;
use App\Services\Pagamenti\RicevutaService;
use App\Settings\RicevuteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Issue #113: dicitura per la detrazione delle spese sportive dei ragazzi da
 * 5 a 18 anni (art. 15, comma 1, lettera i-quinquies del TUIR) sulla
 * ricevuta della quota, con i dati del ragazzo e di chi paga
 * nell'istantanea della ricevuta.
 */
class RicevutaDetrazioneSportTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    private const CF_RAGAZZO = 'BNCLCU14C10H501Z';

    private const CF_TUTORE = 'RSSMRA85T10H501O';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        Notification::fake();
    }

    private function attivaDicitura(array $altro = []): void
    {
        $this->associazione->impostazioni(RicevuteSettings::class)->aggiorna(['detrazione_sport' => true] + $altro);
    }

    private function ragazzo(array $attributi = []): Socio
    {
        return $this->creaSocio([
            'nome' => 'Luca',
            'cognome' => 'Bianchi',
            'data_nascita' => '2014-03-10',
            'codice_fiscale' => self::CF_RAGAZZO,
            'tutore_nome' => 'Maria Rossi',
            'tutore_codice_fiscale' => self::CF_TUTORE,
            ...$attributi,
        ]);
    }

    private function quotaPagata(Socio $socio, string $data = '2026-03-10'): Quota
    {
        return $this->creaQuota($socio, [
            'anno' => (int) substr($data, 0, 4),
            'importo' => 120,
            'tipo' => 'Quota Ordinaria',
            'data_pagamento' => $data,
            'metodo_pagamento' => 'bonifico',
        ]);
    }

    private function emetti(Quota $quota): Ricevuta
    {
        $ricevuta = app(RicevutaService::class)->emettiPerQuota($quota);
        $this->assertNotNull($ricevuta);

        return $ricevuta->fresh();
    }

    private function htmlRicevuta(Ricevuta $ricevuta): string
    {
        $dati = null;
        View::composer('email-conferme.ricevuta-pdf', function ($view) use (&$dati): void {
            $dati ??= $view->getData();
        });

        app(RicevutaService::class)->pdfContent($ricevuta->fresh());
        $this->assertIsArray($dati, 'Il template della ricevuta non è stato renderizzato');

        return view('email-conferme.ricevuta-pdf', $dati)->render();
    }

    /**
     * Circolare 34/E/2008: conta la differenza tra l'anno del pagamento e
     * quello di nascita, non il compleanno.
     *
     * @return array<string, array{string, bool}>
     */
    public static function bordiFascia(): array
    {
        return [
            '4 anni' => ['2022-01-01', false],
            '5 anni (compiuti a dicembre)' => ['2021-12-31', true],
            '18 anni' => ['2008-01-01', true],
            '19 anni (compiuti a dicembre)' => ['2007-12-31', false],
        ];
    }

    #[DataProvider('bordiFascia')]
    public function test_fascia_d_eta_come_differenza_di_anni(string $nascita, bool $atteso): void
    {
        $this->assertSame($atteso, DetrazioneSportivaService::inFascia(Carbon::parse($nascita), 2026));
    }

    public function test_senza_data_di_nascita_il_socio_non_e_nella_fascia(): void
    {
        $this->assertFalse(DetrazioneSportivaService::inFascia(null, 2026));
    }

    #[DataProvider('bordiFascia')]
    public function test_la_ricevuta_riporta_la_dicitura_solo_nella_fascia(string $nascita, bool $atteso): void
    {
        $this->attivaDicitura();
        // Chi ha 18 o 19 anni nell'anno può essere maggiorenne: paga di persona
        $ricevuta = $this->emetti($this->quotaPagata($this->ragazzo(['data_nascita' => $nascita])));

        $this->assertSame($atteso, $ricevuta->detrazione_sport);
        $this->assertSame($atteso, filled($ricevuta->detrazione_testo));
    }

    public function test_dicitura_spenta_per_default(): void
    {
        $this->assertFalse($this->associazione->impostazioni(RicevuteSettings::class)->detrazione_sport);

        $ricevuta = $this->emetti($this->quotaPagata($this->ragazzo()));

        $this->assertFalse($ricevuta->detrazione_sport);
        $this->assertNull($ricevuta->detrazione_testo);
        $this->assertStringNotContainsString('i-quinquies', $this->htmlRicevuta($ricevuta));
    }

    public function test_dicitura_accesa_stampa_ragazzo_e_chi_paga(): void
    {
        $this->attivaDicitura(['detrazione_sport_attivita' => 'nuoto']);

        $ricevuta = $this->emetti($this->quotaPagata($this->ragazzo()));

        $this->assertTrue($ricevuta->detrazione_sport);
        $this->assertSame('Luca Bianchi', $ricevuta->praticante_nome);
        $this->assertSame('2014-03-10', $ricevuta->praticante_data_nascita?->toDateString());
        $this->assertSame(self::CF_RAGAZZO, $ricevuta->praticante_codice_fiscale);
        $this->assertSame('Maria Rossi', $ricevuta->pagante_nome);
        $this->assertSame(self::CF_TUTORE, $ricevuta->pagante_codice_fiscale);
        $this->assertSame('nuoto', $ricevuta->attivita_sportiva);

        $html = $this->htmlRicevuta($ricevuta);
        $this->assertStringContainsString('i-quinquies', $html);
        $this->assertStringContainsString('Luca Bianchi, nato/a il 10/03/2014, codice fiscale '.self::CF_RAGAZZO, $html);
        $this->assertStringContainsString('effettuato da Maria Rossi, codice fiscale '.self::CF_TUTORE, $html);
        $this->assertStringContainsString('Attività sportiva praticata: nuoto.', $html);
        $this->assertStringContainsString('anno 2026', $html);
        $this->assertStringContainsString('€ 120,00', $html);
    }

    public function test_l_attivita_e_la_disciplina_del_tesseramento_della_stagione(): void
    {
        $this->attivaDicitura(['detrazione_sport_attivita' => 'nuoto']);
        $socio = $this->ragazzo();
        // Pagamento di marzo 2026: stagione 2025/2026 (inizio a settembre)
        foreach ([['2025/2026', 'Pallavolo'], ['2024/2025', 'Calcio']] as [$stagione, $disciplina]) {
            TesseramentoSportivo::query()->withoutGlobalScopes()->create([
                'associazione_id' => $this->associazione->id,
                'socio_id' => $socio->id,
                'ente_tipo' => 'FSN',
                'ente_nome' => 'FIPAV',
                'disciplina' => $disciplina,
                'stagione' => $stagione,
            ]);
        }

        $ricevuta = $this->emetti($this->quotaPagata($socio));

        $this->assertSame('Pallavolo', $ricevuta->attivita_sportiva);
    }

    public function test_il_testo_personalizzato_sostituisce_i_segnaposto(): void
    {
        $this->attivaDicitura(['detrazione_sport_testo' => 'Pagato da {pagante} ({codice_fiscale_pagante}) per {praticante} nel {anno}.']);

        $ricevuta = $this->emetti($this->quotaPagata($this->ragazzo()));

        $this->assertSame('Pagato da Maria Rossi ('.self::CF_TUTORE.') per Luca Bianchi nel 2026.', $ricevuta->detrazione_testo);
    }

    public function test_il_maggiorenne_nella_fascia_paga_di_persona(): void
    {
        $this->attivaDicitura();

        // 18 anni compiuti prima del pagamento: nessun tutore richiesto
        $ricevuta = $this->emetti($this->quotaPagata($this->ragazzo([
            'data_nascita' => '2008-01-15',
            'tutore_nome' => null,
            'tutore_codice_fiscale' => null,
        ])));

        $this->assertSame('Luca Bianchi', $ricevuta->pagante_nome);
        $this->assertSame(self::CF_RAGAZZO, $ricevuta->pagante_codice_fiscale);
        $this->assertNotNull($ricevuta->detrazione_testo);
    }

    public function test_l_istantanea_resta_quella_emessa_dopo_la_modifica_del_socio(): void
    {
        $this->attivaDicitura();
        $socio = $this->ragazzo();
        $ricevuta = $this->emetti($this->quotaPagata($socio));

        $socio->update(['tutore_nome' => 'Giulio Verdi', 'tutore_codice_fiscale' => 'VRDGLI75B12F205X', 'codice_fiscale' => 'BNCLCU14C10H501X']);
        $this->associazione->impostazioni(RicevuteSettings::class)->aggiorna(['detrazione_sport_testo' => 'Testo cambiato {pagante}']);

        $html = $this->htmlRicevuta($ricevuta);

        $this->assertStringContainsString('effettuato da Maria Rossi, codice fiscale '.self::CF_TUTORE, $html);
        $this->assertStringNotContainsString('Giulio Verdi', $html);
        $this->assertStringNotContainsString('Testo cambiato', $html);
        $this->assertSame(self::CF_TUTORE, $ricevuta->fresh()->pagante_codice_fiscale);
    }

    public function test_le_ricevute_gia_emesse_non_cambiano(): void
    {
        $socio = $this->ragazzo();
        // Emessa con la dicitura spenta (o prima della funzionalità)
        $ricevuta = $this->emetti($this->quotaPagata($socio));

        $this->attivaDicitura();

        $html = $this->htmlRicevuta($ricevuta);
        $this->assertStringNotContainsString('i-quinquies', $html);
        $ricevuta->refresh();
        $this->assertFalse($ricevuta->detrazione_sport);
        $this->assertNull($ricevuta->pagante_codice_fiscale);
    }

    public function test_senza_codice_fiscale_di_chi_paga_la_dicitura_resta_in_attesa_e_non_stampa_dati_vuoti(): void
    {
        $this->attivaDicitura();
        $socio = $this->ragazzo(['tutore_codice_fiscale' => null]);
        $quota = $this->quotaPagata($socio);
        $ricevuta = $this->emetti($quota);

        $this->assertTrue($ricevuta->detrazione_sport);
        $this->assertTrue($ricevuta->detrazioneInAttesa());
        $this->assertNull($ricevuta->detrazione_testo);
        $this->assertSame(['il codice fiscale del genitore o tutore che paga'], app(DetrazioneSportivaService::class)->mancanti($ricevuta));
        $this->assertStringNotContainsString('i-quinquies', $this->htmlRicevuta($ricevuta));

        // La segreteria che scarica la ricevuta torna alla scheda del socio con l'avviso
        $this->actingAs($this->admin)->get(route('quote.ricevuta', $quota))
            ->assertRedirect(route('soci.show', ['socio' => $socio, 'tab' => 'quote-tessere']))
            ->assertSessionHas('warning', fn (string $messaggio) => str_contains($messaggio, 'manca il codice fiscale del genitore o tutore che paga'));

        $this->actingAs($this->admin)->get(route('soci.show', $socio))
            ->assertOk()
            ->assertSee('avviso-detrazione-sport', false)
            ->assertSee('Ricevuta n. '.$ricevuta->numero_completo.': manca il codice fiscale del genitore o tutore che paga');

        // Può comunque scaricarla senza dicitura
        $this->actingAs($this->admin)->get(route('quote.ricevuta', ['quota' => $quota, 'senza_detrazione' => 1]))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_aggiunto_il_codice_fiscale_la_dicitura_si_completa_e_si_congela(): void
    {
        $this->attivaDicitura();
        $socio = $this->ragazzo(['tutore_codice_fiscale' => null]);
        $quota = $this->quotaPagata($socio);
        $ricevuta = $this->emetti($quota);

        $socio->update(['tutore_codice_fiscale' => self::CF_TUTORE]);

        $this->actingAs($this->admin)->get(route('soci.show', $socio))
            ->assertOk()->assertDontSee('avviso-detrazione-sport', false);
        $this->actingAs($this->admin)->get(route('quote.ricevuta', $quota))
            ->assertOk()->assertHeader('content-type', 'application/pdf');

        $ricevuta->refresh();
        $this->assertFalse($ricevuta->detrazioneInAttesa());
        $this->assertSame(self::CF_TUTORE, $ricevuta->pagante_codice_fiscale);

        // Da qui in poi non cambia più
        $socio->update(['tutore_codice_fiscale' => 'VRDGLI75B12F205X']);
        $this->assertStringContainsString(self::CF_TUTORE, $this->htmlRicevuta($ricevuta));
    }

    public function test_impostazioni_dalla_pagina_delle_configurazioni(): void
    {
        $this->actingAs($this->admin)->get('/configurazioni?section=ricevute')
            ->assertOk()->assertSee('Aggiungi la dicitura per la detrazione')->assertSee('{codice_fiscale_pagante}');

        $this->actingAs($this->admin)->post(route('configurazioni.ricevute'), [
            'detrazione_sport' => '1',
            'detrazione_sport_testo' => 'Testo {pagante}',
            'detrazione_sport_attivita' => 'tennis',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $impostazioni = $this->associazione->fresh()->impostazioni(RicevuteSettings::class);
        $this->assertTrue($impostazioni->detrazione_sport);
        $this->assertSame('Testo {pagante}', $impostazioni->detrazione_sport_testo);
        $this->assertSame('tennis', $impostazioni->detrazione_sport_attivita);

        // Campi vuoti: tornano i valori predefiniti
        $this->actingAs($this->admin)->post(route('configurazioni.ricevute'), [
            'detrazione_sport' => '0',
            'detrazione_sport_testo' => '',
            'detrazione_sport_attivita' => '',
        ])->assertSessionHasNoErrors();

        $impostazioni = $this->associazione->fresh()->impostazioni(RicevuteSettings::class);
        $this->assertFalse($impostazioni->detrazione_sport);
        $this->assertSame(RicevuteSettings::TESTO_DETRAZIONE_DEFAULT, $impostazioni->detrazione_sport_testo);
        $this->assertSame(RicevuteSettings::ATTIVITA_DEFAULT, $impostazioni->detrazione_sport_attivita);
    }

    public function test_il_codice_fiscale_del_tutore_si_salva_dalla_scheda_del_socio(): void
    {
        $socio = $this->ragazzo(['tutore_codice_fiscale' => null, 'tutore_telefono' => '+393331234567', 'tutore_email' => 'maria@example.com']);

        $this->actingAs($this->admin)->get(route('soci.edit', $socio))
            ->assertOk()->assertSee('tutore_codice_fiscale', false);

        $this->actingAs($this->admin)->put(route('soci.update', $socio), [
            'nome' => 'Luca',
            'cognome' => 'Bianchi',
            'email' => $socio->email,
            'numero_socio' => $socio->numero_socio,
            'data_nascita' => '2014-03-10',
            'data_iscrizione' => now()->toDateString(),
            'stato' => Socio::STATO_ATTIVO,
            'tutore_nome' => 'Maria Rossi',
            'tutore_telefono' => '+393331234567',
            'tutore_email' => 'maria@example.com',
            'tutore_codice_fiscale' => strtolower(self::CF_TUTORE),
        ])->assertSessionHasNoErrors();

        $this->assertSame(self::CF_TUTORE, $socio->fresh()->tutore_codice_fiscale);

        $this->actingAs($this->admin)->put(route('soci.update', $socio), [
            'nome' => 'Luca',
            'cognome' => 'Bianchi',
            'email' => $socio->email,
            'numero_socio' => $socio->numero_socio,
            'data_nascita' => '2014-03-10',
            'data_iscrizione' => now()->toDateString(),
            'stato' => Socio::STATO_ATTIVO,
            'tutore_nome' => 'Maria Rossi',
            'tutore_telefono' => '+393331234567',
            'tutore_email' => 'maria@example.com',
            'tutore_codice_fiscale' => 'NONVALIDO',
        ])->assertSessionHasErrors('tutore_codice_fiscale');
    }
}

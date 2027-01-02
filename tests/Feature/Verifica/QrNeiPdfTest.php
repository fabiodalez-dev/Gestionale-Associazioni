<?php

namespace Tests\Feature\Verifica;

use App\Models\Account;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseraTemplate;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Services\Attestati\AttestatiPartecipazione;
use App\Services\Pagamenti\RicevutaService;
use App\Services\Prenotazioni\BigliettoService;
use App\Services\Tessere\TesseraPdfRenderer;
use App\Services\Tessere\TesseraQrService;
use App\Support\OraItaliana;
use chillerlan\QRCode\QRCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/** Il QR si vede davvero nei PDF: Dompdf salta in silenzio un <svg> scritto nella pagina. */
class QrNeiPdfTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        Notification::fake();
        $this->socio = $this->creaSocio(['nome' => 'Mario', 'cognome' => 'Rossignoli']);
    }

    /** L'associazione di prova non ha logo e il socio non ha foto: l'unica immagine è il QR. */
    private function assertQr(string $pdf, string $quale): void
    {
        $this->assertStringStartsWith('%PDF', $pdf, $quale);
        $this->assertSame(1, preg_match_all('#/Subtype\s*/Image#', $pdf), $quale.': manca il QR');
        $this->assertSame(1, preg_match_all('#/Type\s*/Page\b#', $pdf), $quale.': più di una pagina');
    }

    private function scarica(string $indirizzo): string
    {
        $risposta = $this->actingAs($this->admin)->get($indirizzo)->assertOk();

        return $risposta->baseResponse instanceof BinaryFileResponse
            ? (string) file_get_contents($risposta->baseResponse->getFile()->getPathname())
            : (string) $risposta->getContent();
    }

    public function test_biglietto_ricevuta_e_attestato_di_volontariato(): void
    {
        $evento = Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id]);
        $biglietto = Prenotazione::factory()->create([
            'evento_id' => $evento->id, 'associazione_id' => $this->associazione->id,
            'account_id' => Account::factory()->create(['associazione_id' => $this->associazione->id])->id,
        ]);
        $this->assertQr(app(BigliettoService::class)->pdfBinary($biglietto), 'biglietto');

        $ricevuta = app(RicevutaService::class)->emettiPerQuota($this->creaQuota($this->socio, [
            'anno' => 2026, 'importo' => 35, 'data_pagamento' => '2026-03-10', 'metodo_pagamento' => 'bonifico',
        ]));
        $this->assertNotNull($ricevuta);
        $this->assertQr(app(RicevutaService::class)->pdfContent($ricevuta->fresh()), 'ricevuta');

        TurnoAssegnazione::factory()->confermata()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'ore_effettive' => 4,
            'turno_id' => Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => OraItaliana::oggi()->toDateString()])->id,
        ]);
        $this->assertQr($this->scarica(route('registro-ore.attestato', [$this->socio, 'anno' => OraItaliana::oggi()->year])), 'attestato di volontariato');
    }

    public function test_attestato_di_partecipazione_su_una_pagina_anche_con_un_testo_lungo(): void
    {
        $evento = Evento::factory()->pubblicato()->create([
            'associazione_id' => $this->associazione->id, 'data_evento' => now()->subDays(3),
            'attestato' => ['titolo' => 'Laboratorio', 'ore' => '4', 'testo' => str_repeat('Parole di prova. ', 88), 'firmatario' => 'Ada Neri', 'ruolo' => 'La presidente'],
        ]);
        EventoPartecipante::create([
            'associazione_id' => $this->associazione->id, 'evento_id' => $evento->id,
            'socio_id' => $this->socio->id, 'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
        ]);
        app(AttestatiPartecipazione::class)->rilascia($evento, $this->socio->id);

        $this->assertQr($this->scarica("/eventi/{$evento->id}/attestati/pdf"), 'attestato di partecipazione');
    }

    public function test_tessera_a4_da_sola_e_nella_stampa_di_piu_tessere(): void
    {
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);

        $this->assertQr($this->scarica(route('tessere.pdf', $tessera)), 'tessera A4');
        $this->assertQr($this->scarica(route('tessere.stampa-massiva', ['anno' => $tessera->anno_validita])), 'stampa di più tessere');
    }

    public function test_il_segnaposto_del_qr_diventa_un_disegno_e_il_resto_resta_testo(): void
    {
        $this->socio->update(['nome' => 'Mario <b>']);
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        TesseraTemplate::create([
            'associazione_id' => $this->associazione->id, 'tipo_socio_id' => null, 'titolo' => 'Generico',
            'contenuto' => "Ciao {NOME} <i>\n{QR_CODE}", 'attivo' => true,
        ]);

        $renderer = app(TesseraPdfRenderer::class);
        $card = $renderer->datiCard($tessera, $this->associazione->fresh(), false);

        $this->assertStringStartsWith("Ciao Mario &lt;b&gt; &lt;i&gt;<br />\n<img src=\"data:image/png;base64,", $card['testoTessera']);
        // Con la parentesi: le sole lettere «svg» capitano anche nel base64 dell'immagine
        $this->assertStringNotContainsString('<svg', $card['testoTessera']);
        // Sulle tessere piccole il testo è una riga sola, senza disegni
        $this->assertStringNotContainsString('img', $card['testoRidotto']);
        $this->assertStringNotContainsString('data:', $card['testoRidotto']);
    }

    public function test_il_qr_si_legge(): void
    {
        $indirizzo = 'https://associazione.example.it/verifica-documento/ABCD-EFGH-JKMN';
        $immagine = app(TesseraQrService::class)->perPdf($indirizzo);

        $this->assertStringStartsWith('data:image/png;base64,', $immagine);
        $this->assertSame($indirizzo, (string) (new QRCode)->readFromBlob((string) base64_decode(substr($immagine, 22), true)));
    }
}

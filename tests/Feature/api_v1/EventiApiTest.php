<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DocumentazioneApi;
use Tests\TestCase;

/** Eventi letti da un altro sito: che cosa si può mostrare e in che stato è (#412). */
class EventiApiTest extends TestCase
{
    use DocumentazioneApi;
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-01 10:00:00');
        $this->associazione = Associazione::factory()->create(['slug' => 'faro', 'frontend_pubblico_attivo' => true]);
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'prova', 'nome' => 'Sito', 'permessi' => ['eventi:read'], 'attiva' => true]);
        ApiKey::create(['associazione_id' => null, 'globale' => true, 'api_key' => 'globale', 'nome' => 'Tutte', 'permessi' => ['*'], 'attiva' => true]);
    }

    private function leggi(string $percorso, string $chiave = 'prova'): TestResponse
    {
        return $this->getJson('/api/v1/'.$percorso, ['X-API-Key' => $chiave]);
    }

    /** @param array<string, mixed> $dati */
    private function evento(string $titolo, array $dati = []): Evento
    {
        return Evento::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'titolo' => $titolo, 'data_evento' => '2026-07-10 18:30:00', 'stato_pubblicazione' => Evento::STATO_PUBBLICATO]);
    }

    public function test_un_evento_dice_tutto_quello_che_serve_a_un_sito(): void
    {
        $evento = $this->evento('Gita', ['data_fine' => '2026-07-10 20:00:00', 'luogo' => 'Lecco', 'latitudine' => 45.85, 'longitudine' => 9.39, 'prezzo' => 12, 'capienza' => 30]);
        $dati = $this->leggi('eventi/'.$evento->id)->assertOk()->json('evento');

        // Quello di prima non cambia; il resto si aggiunge, con il fuso
        $this->assertSame('2026-07-10 18:30:00', $dati['data_evento']);
        $this->assertSame(['2026-07-10T18:30:00+02:00', '2026-07-10T20:00:00+02:00'], [$dati['data_inizio'], $dati['data_fine']]);
        $this->assertSame(['pubblicato', false, 30, true, true, false, false, null], array_values(array_intersect_key($dati, array_flip(['stato_pubblicazione', 'solo_soci', 'capienza', 'iscrizioni_aperte', 'prenotabile', 'annullato', 'rinviato', 'avviso_cambio']))));
        $this->assertSame(route('pubblico.eventi.show', ['associazione' => 'faro', 'evento' => $evento->id]), $dati['url_pubblico']);
        $this->assertSame($dati, $this->leggi('eventi')->assertOk()->json('eventi.0'));

        // Le iscrizioni aprono più avanti: l'interruttore è acceso, ma non si prenota ancora
        $evento->update(['iscrizioni_dal' => '2026-06-01 00:00:00']);
        $this->leggi('eventi/'.$evento->id)->assertJsonPath('evento.iscrizioni_aperte', true)->assertJsonPath('evento.prenotabile', false);
        $evento->update(['iscrizioni_dal' => null, 'rinviato_dal' => '2026-07-10 18:30:00', 'rinviato_at' => now(), 'data_evento' => '2026-08-01 09:00:00', 'avviso_cambio' => 'Pioggia']);
        $this->leggi('eventi/'.$evento->id)->assertJsonPath('evento.rinviato', true)->assertJsonPath('evento.rinviato_dal', '2026-07-10T18:30:00+02:00')->assertJsonPath('evento.avviso_cambio', 'Pioggia');
        $evento->update(['annullato_at' => now()]);
        $this->leggi('eventi/'.$evento->id)->assertJsonPath('evento.annullato', true)->assertJsonPath('evento.rinviato', false)->assertJsonPath('evento.prenotabile', false);
    }

    public function test_a_posti_finiti_non_e_prenotabile_senza_lista_d_attesa(): void
    {
        $evento = $this->evento('Gita', ['capienza' => 3, 'lista_attesa_attiva' => false]);
        $illimitato = $this->evento('Festa', ['capienza' => null]);
        $legge = fn (Evento $e): array => [$this->leggi('eventi/'.$e->id)->json('evento.posti_disponibili'), $this->leggi('eventi/'.$e->id)->json('evento.prenotabile')];
        $this->assertSame([[3, true], [null, true]], [$legge($evento), $legge($illimitato)]);

        $dati = ['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id];
        Prenotazione::factory()->create($dati + ['posti' => 3, 'stato' => Prenotazione::STATO_IN_ATTESA_PAGAMENTO]);
        Prenotazione::factory()->create($dati + ['posti' => 2, 'stato' => Prenotazione::STATO_ANNULLATA]);
        $this->assertSame([0, false], $legge($evento));
        // Nell'elenco gli stessi numeri, con una sola query per tutti
        $elenco = collect($this->leggi('eventi')->json('eventi'))->keyBy('titolo');
        $this->assertSame([0, false, null, true], [$elenco['Gita']['posti_disponibili'], $elenco['Gita']['prenotabile'], $elenco['Festa']['posti_disponibili'], $elenco['Festa']['prenotabile']]);
        $evento->update(['lista_attesa_attiva' => true]);
        $this->assertSame([0, true], $legge($evento));
    }

    public function test_associazione_disattivata_e_immagine(): void
    {
        $evento = $this->evento('Gita', ['immagine_url' => '/storage/gita.jpg']);
        $this->leggi('eventi/'.$evento->id)->assertJsonPath('evento.immagine_url', url('/storage/gita.jpg'));
        // Di un altro sito: chi la mostra manderebbe lì i suoi visitatori
        $evento->update(['immagine_url' => 'https://immagini.example/gita.jpg']);
        $this->leggi('eventi/'.$evento->id)->assertJsonPath('evento.immagine_url', null);
        $evento->update(['immagine_url' => null]);
        $this->leggi('eventi/'.$evento->id)->assertJsonPath('evento.immagine_url', null);

        // La pagina pubblica risponderebbe 404
        $this->associazione->update(['attiva' => false]);
        $this->leggi('eventi/'.$evento->id, 'globale')->assertOk()->assertJsonPath('evento.url_pubblico', null);
        $this->leggi('eventi', 'globale')->assertOk()->assertJsonPath('eventi.0.url_pubblico', null);
    }

    public function test_i_filtri_per_un_sito(): void
    {
        $this->evento('Aperto');
        $this->evento('Per i soci', ['solo_soci' => true]);
        $bozza = $this->evento('Bozza', ['stato_pubblicazione' => Evento::STATO_BOZZA]);
        $this->evento('Vecchio', ['stato_pubblicazione' => Evento::STATO_ARCHIVIATO]);
        $titoli = fn (string $filtri): array => collect($this->leggi('eventi'.$filtri)->assertOk()->json('eventi'))->pluck('titolo')->sort()->values()->all();

        // Senza filtri resta com'era
        $this->assertSame(['Aperto', 'Bozza', 'Per i soci', 'Vecchio'], $titoli(''));
        $this->assertSame(['Aperto'], $titoli('?pubblici=1'));
        $this->assertSame(['Aperto'], $titoli('?pubblici=true'));
        $this->assertCount(4, $titoli('?pubblici=0'));
        $this->leggi('eventi?pubblici=si')->assertStatus(400)->assertJsonPath('code', 'invalid_filter');
        $this->assertSame(['Aperto', 'Per i soci'], $titoli('?stato_pubblicazione=pubblicato'));
        $this->assertSame([], $titoli('?pubblici=1&stato_pubblicazione=bozza'));
        $this->leggi('eventi?stato_pubblicazione=altro')->assertStatus(400)->assertJsonPath('code', 'invalid_stato');
        $this->leggi('eventi?stato_pubblicazione[]=bozza')->assertStatus(400);
        // Una bozza non ha una pagina da aprire
        $this->leggi('eventi/'.$bozza->id)->assertOk()->assertJsonPath('evento.url_pubblico', null);
    }

    public function test_senza_mini_sito_non_c_e_un_indirizzo_e_la_chiave_globale_dice_di_chi_e(): void
    {
        $evento = $this->evento('Gita');
        $this->associazione->update(['frontend_pubblico_attivo' => false]);
        $this->leggi('eventi/'.$evento->id)->assertOk()->assertJsonPath('evento.url_pubblico', null)->assertJsonMissingPath('evento.associazione_nome');
        $this->leggi('eventi', 'globale')->assertOk()->assertJsonPath('eventi.0.associazione_id', $this->associazione->id)->assertJsonPath('eventi.0.associazione_nome', $this->associazione->nome);
    }

    public function test_la_documentazione_descrive_le_risposte_vere(): void
    {
        $evento = $this->evento('Gita');
        $this->assertDocumentata('/eventi', 'eventi', (array) $this->leggi('eventi')->json(), ['futuri', 'oggi', 'pubblici', 'stato_pubblicazione', 'page', 'limit']);
        $this->assertDocumentata('/eventi/{id}', 'evento', (array) $this->leggi('eventi/'.$evento->id)->json());
    }
}

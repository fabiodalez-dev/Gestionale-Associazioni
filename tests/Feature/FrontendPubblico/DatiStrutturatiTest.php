<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Sede;
use App\Models\Spazio;
use App\Services\FrontendPubblico\DatiStrutturati;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Dati strutturati schema.org (JSON-LD) del mini-sito pubblico (issue #40).
 */
class DatiStrutturatiTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create([
            'nome' => 'Circolo Strutturato',
            'slug' => 'circolo-strutturato',
            'frontend_pubblico_attivo' => true,
            'descrizione_pubblica' => "<p>Un circolo <strong>culturale</strong>\ncon tante attività.</p>",
            'indirizzo' => 'Via Roma 1',
            'citta' => 'Torino',
            'provincia' => 'TO',
            'cap' => '10100',
        ]);
    }

    /**
     * Blocchi ld+json della pagina, decodificati.
     *
     * @return list<array<string, mixed>>
     */
    private function blocchi(TestResponse $response): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', (string) $response->getContent(), $trovati);

        return array_map(function (string $json): array {
            $dati = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $this->assertIsArray($dati);

            return $dati;
        }, $trovati[1]);
    }

    private function assertSenzaVuoti(array $dati, string $percorso = ''): void
    {
        foreach ($dati as $chiave => $valore) {
            $this->assertNotNull($valore, "Valore null in {$percorso}{$chiave}");
            $this->assertNotSame('', $valore, "Stringa vuota in {$percorso}{$chiave}");
            $this->assertNotSame([], $valore, "Array vuoto in {$percorso}{$chiave}");

            if (is_array($valore)) {
                $this->assertSenzaVuoti($valore, $percorso.$chiave.'.');
            }
        }
    }

    private function evento(array $attributi = []): Evento
    {
        return Evento::factory()->pubblicato()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Concerto d\'autunno',
            'data_evento' => now()->addDays(10)->setTime(21, 0),
            'data_fine' => now()->addDays(10)->setTime(23, 0),
            'luogo' => 'Teatro Comunale',
        ], $attributi));
    }

    public function test_home_espone_l_organizzazione_ngo(): void
    {
        $blocchi = $this->blocchi($this->get('/a/circolo-strutturato')->assertOk());

        $this->assertCount(1, $blocchi);
        $ngo = $blocchi[0];
        $this->assertSenzaVuoti($ngo);

        $this->assertSame('https://schema.org', $ngo['@context']);
        $this->assertSame('NGO', $ngo['@type']);
        $this->assertSame(route('pubblico.home.show', 'circolo-strutturato').'#organizzazione', $ngo['@id']);
        $this->assertSame('Circolo Strutturato', $ngo['name']);
        $this->assertSame('Un circolo culturale con tante attività.', $ngo['description']);
        $this->assertSame('PostalAddress', $ngo['address']['@type']);
        $this->assertSame('Torino', $ngo['address']['addressLocality']);
        $this->assertSame($this->associazione->email, $ngo['email']);
    }

    public function test_associazione_senza_logo_ne_indirizzo_non_genera_chiavi_vuote(): void
    {
        $this->associazione->update([
            'indirizzo' => null,
            'citta' => null,
            'provincia' => null,
            'cap' => null,
            'telefono' => null,
            'descrizione_pubblica' => null,
            'logo_url' => null,
        ]);

        $ngo = $this->blocchi($this->get('/a/circolo-strutturato')->assertOk())[0];

        $this->assertSenzaVuoti($ngo);
        $this->assertArrayNotHasKey('address', $ngo);
        $this->assertArrayNotHasKey('logo', $ngo);
        $this->assertArrayNotHasKey('telephone', $ngo);
        $this->assertArrayNotHasKey('description', $ngo);
        $this->assertArrayNotHasKey('sameAs', $ngo);
    }

    public function test_pagina_evento_espone_l_event(): void
    {
        $evento = $this->evento();

        $blocchi = $this->blocchi($this->get("/a/circolo-strutturato/eventi/{$evento->id}")->assertOk());

        $this->assertCount(1, $blocchi);
        $event = $blocchi[0];
        $this->assertSenzaVuoti($event);

        $this->assertSame('Event', $event['@type']);
        $this->assertSame('Concerto d\'autunno', $event['name']);
        $this->assertSame(route('pubblico.eventi.show', ['circolo-strutturato', $evento->id]), $event['url']);
        $this->assertSame(OraItaliana::istante($evento->data_evento)->toIso8601String(), $event['startDate']);
        $this->assertSame(OraItaliana::istante($evento->data_fine)->toIso8601String(), $event['endDate']);
        $this->assertSame('https://schema.org/EventScheduled', $event['eventStatus']);
        $this->assertSame('https://schema.org/OfflineEventAttendanceMode', $event['eventAttendanceMode']);
        $this->assertSame(['@type' => 'Place', 'name' => 'Teatro Comunale', 'address' => 'Teatro Comunale'], $event['location']);
        $this->assertSame(route('pubblico.home.show', 'circolo-strutturato').'#organizzazione', $event['organizer']['@id']);
        $this->assertSame('Circolo Strutturato', $event['organizer']['name']);
    }

    public function test_evento_gratuito_e_illimitato_non_ha_offers(): void
    {
        $evento = $this->evento(['prezzo' => 0, 'capienza' => null]);

        $event = $this->blocchi($this->get("/a/circolo-strutturato/eventi/{$evento->id}")->assertOk())[0];

        $this->assertArrayNotHasKey('offers', $event);
    }

    public function test_evento_a_pagamento_ha_offers_in_euro(): void
    {
        $evento = $this->evento(['prezzo' => 12.5, 'capienza' => 50]);

        $offerta = $this->blocchi($this->get("/a/circolo-strutturato/eventi/{$evento->id}")->assertOk())[0]['offers'];

        $this->assertSame('Offer', $offerta['@type']);
        $this->assertSame('12.50', $offerta['price']);
        $this->assertSame('EUR', $offerta['priceCurrency']);
        $this->assertSame('https://schema.org/LimitedAvailability', $offerta['availability']);
        $this->assertArrayHasKey('validFrom', $offerta);
    }

    public function test_evento_esaurito_e_sold_out(): void
    {
        $evento = $this->evento(['capienza' => 2]);
        Prenotazione::factory()->create(['evento_id' => $evento->id, 'posti' => 2]);

        $offerta = $this->blocchi($this->get("/a/circolo-strutturato/eventi/{$evento->id}")->assertOk())[0]['offers'];

        $this->assertSame('https://schema.org/SoldOut', $offerta['availability']);
        $this->assertSame('0.00', $offerta['price']);
    }

    public function test_titolo_con_chiusura_script_resta_json_valido(): void
    {
        $evento = $this->evento(['titolo' => 'Serata </script><script>alert(1)</script> & "amici"']);

        $response = $this->get("/a/circolo-strutturato/eventi/{$evento->id}")->assertOk();

        $this->assertStringNotContainsString('</script><script>alert(1)', (string) $response->getContent());
        $event = $this->blocchi($response)[0];
        $this->assertSame('Serata </script><script>alert(1)</script> & "amici"', $event['name']);
    }

    public function test_luogo_da_spazio_con_indirizzo_della_sede_e_luogo_online(): void
    {
        $sede = Sede::query()->create([
            'nome' => 'Sede centrale',
            'associazione_id' => $this->associazione->id,
            'indirizzo' => 'Corso Francia 10',
            'citta' => 'Torino',
            'cap' => '10138',
        ]);
        $spazio = Spazio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'sede_id' => $sede->id,
            'nome' => 'Sala grande',
        ]);
        $inSala = $this->evento(['spazio_id' => $spazio->id, 'luogo' => null]);
        $online = $this->evento(['luogo' => 'https://meet.example.org/serata']);

        $luogo = $this->blocchi($this->get("/a/circolo-strutturato/eventi/{$inSala->id}")->assertOk())[0]['location'];
        $this->assertSame('Place', $luogo['@type']);
        $this->assertSame('Sala grande', $luogo['name']);
        $this->assertSame('Corso Francia 10', $luogo['address']['streetAddress']);

        $event = $this->blocchi($this->get("/a/circolo-strutturato/eventi/{$online->id}")->assertOk())[0];
        $this->assertSame(['@type' => 'VirtualLocation', 'url' => 'https://meet.example.org/serata'], $event['location']);
        $this->assertSame('https://schema.org/OnlineEventAttendanceMode', $event['eventAttendanceMode']);
    }

    public function test_script_toglie_i_vuoti_in_modo_ricorsivo(): void
    {
        $servizio = app(DatiStrutturati::class);

        $html = $servizio->script([
            '@type' => 'Thing',
            'name' => 'Nome',
            'vuota' => '',
            'nulla' => null,
            'lista' => ['', null, 'a'],
            'oggetto' => ['@type' => 'PostalAddress', 'streetAddress' => null],
            'annidato' => ['x' => ['y' => []]],
        ]);

        $this->assertSame('<script type="application/ld+json">{"@type":"Thing","name":"Nome","lista":["a"]}</script>', $html);
    }
}

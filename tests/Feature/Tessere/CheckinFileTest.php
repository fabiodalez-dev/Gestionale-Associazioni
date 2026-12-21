<?php

namespace Tests\Feature\Tessere;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Tessera;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;

/**
 * Check-in di un evento da un file del lettore (issue #66): codici validi,
 * ripetuti, sconosciuti e un socio non attivo, senza doppie scritture su
 * EventoPartecipante; biglietti riconosciuti come fa lo scanner.
 */
class CheckinFileTest extends TessereTestCase
{
    use RefreshDatabase;

    public function test_file_con_codici_validi_ripetuti_sconosciuti_e_socio_non_attivo(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $evento = Evento::factory()->create(['associazione_id' => $assoc->id]);

        $mario = Socio::factory()->create(['associazione_id' => $assoc->id, 'numero_socio' => 'S-1']);
        $tesseraMario = Tessera::factory()->create(['socio_id' => $mario->id, 'associazione_id' => $assoc->id]);
        $lucia = Socio::factory()->create(['associazione_id' => $assoc->id, 'numero_socio' => 'S-2']);
        $sospeso = Socio::factory()->sospeso()->create(['associazione_id' => $assoc->id, 'numero_socio' => 'S-3']);

        $righe = [
            route('tessere.verifica', $tesseraMario->id),  // 1 registrato (URL del QR)
            '',                                             // 2 vuota, saltata
            'S-1',                                          // 3 stesso socio, altro codice: già registrato
            'S-2',                                          // 4 registrato (numero socio)
            'S-2',                                          // 5 ripetuto nel file
            'S-3',                                          // 6 non valido (socio non attivo)
            'SCONOSCIUTO',                                  // 7 non trovato
            'https://example.org/qualcosa',                 // 8 non valido (URL non riconosciuto)
            strtoupper($tesseraMario->id),                  // 9 stessa tessera della riga 1: ripetuto
        ];
        $file = UploadedFile::fake()->createWithContent('letture.txt', "\xEF\xBB\xBF".implode("\r\n", $righe)."\r\n");

        $response = $this->actingAs($admin)->post(route('tessere.checkin.file'), [
            'evento_id' => $evento->id,
            'file' => $file,
        ]);

        $response->assertRedirect(route('tessere.checkin'));
        $esito = session('esito_file');
        $this->assertSame([
            'registrato' => 2,
            'gia_registrato' => 1,
            'non_trovato' => 1,
            'non_valido' => 2,
            'ripetuto' => 2,
        ], $esito['conteggi']);
        $this->assertSame([6, 7, 8], array_column($esito['errori'], 'riga'));
        $this->assertSame('SCONOSCIUTO', $esito['errori'][1]['codice']);

        // Nessuna doppia scrittura
        $this->assertSame(1, EventoPartecipante::query()->where('evento_id', $evento->id)->where('socio_id', $mario->id)->count());
        $this->assertSame(1, EventoPartecipante::query()->where('evento_id', $evento->id)->where('socio_id', $lucia->id)->count());
        $this->assertSame(0, EventoPartecipante::query()->where('socio_id', $sospeso->id)->count());
        $this->assertSame(2, EventoPartecipante::query()->where('evento_id', $evento->id)->count());

        // Il riepilogo compare nella pagina del check-in
        $this->actingAs($admin)->withSession(['esito_file' => $esito])->get(route('tessere.checkin'))
            ->assertOk()
            ->assertSee('Registrati: 2')
            ->assertSee('SCONOSCIUTO');
    }

    public function test_biglietti_da_file_con_csv_e_evento_diverso(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $evento = Evento::factory()->create(['associazione_id' => $assoc->id]);
        $altroEvento = Evento::factory()->create(['associazione_id' => $assoc->id]);
        $account = Account::factory()->create(['associazione_id' => $assoc->id]);

        $biglietto = Prenotazione::factory()->create([
            'evento_id' => $evento->id, 'associazione_id' => $assoc->id, 'account_id' => $account->id, 'posti' => 2,
        ]);
        $altroBiglietto = Prenotazione::factory()->create([
            'evento_id' => $altroEvento->id, 'associazione_id' => $assoc->id, 'account_id' => $account->id, 'posti' => 1,
        ]);

        $csv = "codice;ora\n"
            .strtolower($biglietto->codice).";10:00\n"          // registrato (PRN in minuscolo)
            .strtoupper($biglietto->qr_token).";10:01\n"       // stesso biglietto via token: già utilizzato
            .$biglietto->codice.";10:02\n"                     // ripetuto (stessa chiave della riga 2)
            .$altroBiglietto->codice.";10:03\n";               // biglietto di un altro evento

        $this->actingAs($admin)->post(route('tessere.checkin.file'), [
            'evento_id' => $evento->id,
            'file' => UploadedFile::fake()->createWithContent('letture.csv', $csv),
        ])->assertRedirect(route('tessere.checkin'));

        $esito = session('esito_file');
        // L'intestazione "codice" è un numero tessera/socio inesistente
        $this->assertSame(1, $esito['conteggi']['registrato']);
        $this->assertSame(1, $esito['conteggi']['gia_registrato']);
        $this->assertSame(1, $esito['conteggi']['ripetuto']);
        $this->assertSame(1, $esito['conteggi']['non_valido']);
        $this->assertSame(1, $esito['conteggi']['non_trovato']);

        $this->assertSame(2, (int) $biglietto->fresh()->posti_entrati);
        $this->assertSame(0, (int) $altroBiglietto->fresh()->posti_entrati);
    }

    public function test_evento_obbligatorio_e_del_tenant(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $eventoAltrui = Evento::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);

        $this->actingAs($admin)->from(route('tessere.checkin'))->post(route('tessere.checkin.file'), [
            'file' => UploadedFile::fake()->createWithContent('l.txt', "S-1\n"),
        ])->assertSessionHasErrors('evento_id');

        $this->actingAs($admin)->from(route('tessere.checkin'))->post(route('tessere.checkin.file'), [
            'evento_id' => $eventoAltrui->id,
            'file' => UploadedFile::fake()->createWithContent('l.txt', "S-1\n"),
        ])->assertSessionHasErrors('evento_id');

        $this->assertSame(0, EventoPartecipante::query()->withoutGlobalScopes()->count());
    }

    public function test_codici_oltre_i_limiti_dello_scanner_non_validi(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $evento = Evento::factory()->create(['associazione_id' => $assoc->id]);

        $righe = ['PRN-'.str_repeat('A', 17), str_repeat('9', 51)];

        $this->actingAs($admin)->post(route('tessere.checkin.file'), [
            'evento_id' => $evento->id,
            'file' => UploadedFile::fake()->createWithContent('l.txt', implode("\n", $righe)),
        ])->assertRedirect(route('tessere.checkin'));

        $esito = session('esito_file');
        $this->assertSame(2, $esito['conteggi']['non_valido']);
        $this->assertSame([1, 2], array_column($esito['errori'], 'riga'));
        $this->assertSame(0, EventoPartecipante::query()->withoutGlobalScopes()->count());
    }

    public function test_file_troppo_lungo_o_non_testuale_rifiutato(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $evento = Evento::factory()->create(['associazione_id' => $assoc->id]);

        $lungo = implode("\n", array_map(fn ($i) => 'C'.$i, range(1, 2001)));
        $this->actingAs($admin)->from(route('tessere.checkin'))->post(route('tessere.checkin.file'), [
            'evento_id' => $evento->id,
            'file' => UploadedFile::fake()->createWithContent('l.txt', $lungo),
        ])->assertSessionHasErrors('file');

        $this->actingAs($admin)->from(route('tessere.checkin'))->post(route('tessere.checkin.file'), [
            'evento_id' => $evento->id,
            'file' => UploadedFile::fake()->image('foto.jpg'),
        ])->assertSessionHasErrors('file');
    }

    public function test_pagina_checkin_ha_il_modulo_di_caricamento(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);

        $this->actingAs($admin)->get(route('tessere.checkin'))
            ->assertOk()
            ->assertSee(route('tessere.checkin.file'), false)
            ->assertSee('enctype="multipart/form-data"', false);
    }
}

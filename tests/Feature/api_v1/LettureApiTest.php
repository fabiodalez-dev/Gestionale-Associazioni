<?php

namespace Tests\Feature\api_v1;

use App\Http\Middleware\ApiV1\AuthenticateApiV1;
use App\Models\Account;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Donazione;
use App\Models\Evento;
use App\Models\ModuloOnline;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RispostaModulo;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DocumentazioneApi;
use Tests\TestCase;

/** Donazioni, prenotazioni, risposte ai moduli e singola quota via API v1 (#325). */
class LettureApiTest extends TestCase
{
    use DocumentazioneApi;
    use RefreshDatabase;

    private Associazione $associazione;

    private Associazione $altra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->associazione = Associazione::factory()->create();
        $this->altra = Associazione::factory()->create();
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'prova', 'nome' => 'Sito', 'permessi' => ['quote:read', 'donazioni:read', 'prenotazioni:read', 'moduli.risposte:read'], 'attiva' => true]);
        ApiKey::create(['associazione_id' => null, 'globale' => true, 'api_key' => 'globale', 'nome' => 'Tutte', 'permessi' => ['*'], 'attiva' => true]);
    }

    private function leggi(string $percorso, string $chiave = 'prova'): TestResponse
    {
        return $this->getJson('/api/v1/'.$percorso, ['X-API-Key' => $chiave]);
    }

    /** @param array<string, mixed> $dati */
    private function risposta(?ModuloOnline $modulo = null, array $dati = []): RispostaModulo
    {
        $modulo ??= $this->modulo($this->associazione);

        return RispostaModulo::query()->withoutGlobalScopes()->create($dati + [
            'associazione_id' => $modulo->associazione_id, 'modulo_id' => $modulo->id, 'informativa' => 'Per la gita', 'elimina_il' => now()->addDays(5),
            'dati' => ['c0000000a' => ['etichetta' => 'Taglia', 'tipo' => 'text', 'valore' => 'M']],
        ]);
    }

    private function modulo(Associazione $associazione): ModuloOnline
    {
        return ModuloOnline::query()->withoutGlobalScopes()->create([
            'associazione_id' => $associazione->id, 'titolo' => 'Gita', 'accesso' => 'invito', 'pubblicato' => true, 'informativa' => 'Per la gita', 'giorni_conservazione' => 30,
            'campi' => [['id' => 'c0000000a', 'etichetta' => 'Taglia', 'tipo' => 'text', 'opzioni' => [], 'obbligatorio' => true, 'aiuto' => null]],
        ]);
    }

    public function test_una_quota(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada']);
        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'data_pagamento' => '2026-03-01', 'metodo_pagamento' => 'Contanti']);
        $altrui = Quota::factory()->create(['associazione_id' => $this->altra->id, 'socio_id' => Socio::factory()->create(['associazione_id' => $this->altra->id])->id]);

        $dati = $this->leggi('quote/dettaglio/'.$quota->id)->assertOk()->json('quota');
        $this->assertSame([$quota->id, $socio->id, 'Ada', '2026-03-01', 'Contanti', 'Pagata'], [$dati['id'], $dati['socio_id'], $dati['nome'], $dati['data_pagamento'], $dati['metodo_pagamento'], $dati['stato']]);
        $this->assertArrayNotHasKey('associazione_id', $dati);

        $this->leggi('quote/dettaglio/'.$altrui->id)->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->leggi('quote/dettaglio/'.$altrui->id, 'globale')->assertOk()->assertJsonPath('quota.associazione_id', $this->altra->id);
        // L'indirizzo di prima, con l'identificativo del socio, resta
        $this->leggi('quote/'.$socio->id)->assertOk()->assertJsonCount(1, 'quote');
    }

    public function test_donazioni_senza_il_nome_di_chi_resta_anonimo(): void
    {
        $nota = Donazione::factory()->pagata()->create(['associazione_id' => $this->associazione->id, 'donatore_nome' => 'Ada Rossi', 'importo' => 20]);
        $anonima = Donazione::factory()->anonima()->create(['associazione_id' => $this->associazione->id, 'donatore_nome' => 'Rita Riservata', 'donatore_email' => 'rita@example.com', 'donatore_codice_fiscale' => 'RSSMRA85T10A562S']);
        $altrui = Donazione::factory()->create(['associazione_id' => $this->altra->id]);

        $elenco = $this->leggi('donazioni')->assertOk()->assertJsonPath('total', 2);
        $testo = (string) $elenco->getContent().$this->leggi('donazioni/'.$anonima->id)->assertOk()->assertJsonPath('donazione.anonimo', true)->getContent();
        foreach (['Riservata', 'rita@example.com', 'RSSMRA85T10A562S'] as $dato) {
            $this->assertStringNotContainsString($dato, $testo);
        }
        $this->leggi('donazioni/'.$nota->id)->assertOk()->assertJsonPath('donazione.donatore_nome', 'Ada Rossi')->assertJsonPath('donazione.importo', '20.00');
        $this->leggi('donazioni?stato=pagata')->assertJsonPath('total', 1)->assertJsonPath('donazioni.0.id', $nota->id);
        $this->leggi('donazioni?stato=boh')->assertStatus(400)->assertJsonPath('code', 'invalid_stato');
        $this->leggi('donazioni?stato[]=pagata')->assertStatus(400);
        $this->leggi('donazioni/'.$altrui->id)->assertNotFound();
    }

    public function test_elenchi_a_pagine_e_chiave_globale(): void
    {
        Donazione::factory()->count(3)->create(['associazione_id' => $this->associazione->id]);
        Donazione::factory()->create(['associazione_id' => $this->altra->id]);

        $prima = $this->leggi('donazioni?limit=2')->assertJsonCount(2, 'donazioni')->json('donazioni.*.id');
        $seconda = $this->leggi('donazioni?limit=2&page=2')->assertJsonCount(1, 'donazioni')->json('donazioni.*.id');
        $this->assertCount(3, array_unique([...$prima, ...$seconda]));

        $this->leggi('donazioni', 'globale')->assertJsonPath('total', 4);
        $this->leggi('donazioni?associazione_id='.$this->altra->id, 'globale')->assertJsonPath('total', 1);
        // Chi è di un'associazione non ne sceglie un'altra
        $this->assertNotContains($this->altra->id, $this->leggi('donazioni?associazione_id='.$this->altra->id)->json('donazioni.*.associazione_id'));
    }

    public function test_prenotazioni_con_chi_partecipa(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Gita']);
        $figlio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'email' => 'ada@example.com']);
        $prenotazione = Prenotazione::factory()->create(['evento_id' => $evento->id, 'account_id' => $account->id, 'socio_tutelato_id' => $figlio->id, 'qr_token' => 'gettone-del-biglietto']);
        $prenotazione->partecipanti()->create(['associazione_id' => $this->associazione->id, 'posto' => 1, 'nome' => 'Leo', 'cognome' => 'Blu', 'data_nascita' => '2015-02-03']);
        $prenotazione->righe()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ridotto', 'prezzo' => 5, 'quantita' => 1, 'extra' => false]);
        $altrui = Prenotazione::factory()->annullata()->create(['evento_id' => Evento::factory()->create(['associazione_id' => $this->altra->id])->id]);

        $risposta = $this->leggi('prenotazioni/'.$prenotazione->id)->assertOk()
            ->assertJsonPath('prenotazione.evento', 'Gita')->assertJsonPath('prenotazione.email', 'ada@example.com')->assertJsonPath('prenotazione.socio_id', $figlio->id)
            ->assertJsonPath('prenotazione.partecipanti.0.nome', 'Leo')->assertJsonPath('prenotazione.partecipanti.0.data_nascita', '2015-02-03')
            ->assertJsonPath('prenotazione.righe.0.nome', 'Ridotto');
        // Con il gettone si entrerebbe al posto suo
        $this->assertStringNotContainsString('gettone-del-biglietto', (string) $risposta->getContent());

        $elenco = $this->leggi('prenotazioni?stato=confermata&evento_id='.$evento->id)->assertJsonPath('total', 1);
        $this->assertArrayNotHasKey('partecipanti', $elenco->json('prenotazioni.0'));
        $this->leggi('prenotazioni?stato=annullata')->assertJsonPath('total', 0);
        $this->leggi('prenotazioni?evento_id=xx')->assertStatus(400)->assertJsonPath('code', 'invalid_id');
        $this->leggi('prenotazioni?stato=boh')->assertStatus(400);
        $this->leggi('prenotazioni/'.$altrui->id)->assertNotFound();

        // Anche se poi l'evento e l'account finiscono nel cestino
        $evento->delete();
        $account->delete();
        $this->leggi('prenotazioni/'.$prenotazione->id)->assertOk()->assertJsonPath('prenotazione.evento', 'Gita');
    }

    public function test_istruttoria_esposta_e_filtrabile(): void
    {
        $modulo = $this->modulo($this->associazione);
        $modulo->update(['istruttoria' => true]);
        $verificata = $this->risposta($modulo, ['stato' => 'verificata', 'nota_interna' => 'Riservata']);
        $this->risposta($modulo, ['stato' => 'nuova']);

        $this->leggi('moduli')->assertOk()->assertJsonPath('moduli.0.istruttoria', true);
        $this->leggi("moduli/{$modulo->id}")->assertOk()->assertJsonPath('modulo.istruttoria', true);
        $this->leggi("moduli/{$modulo->id}/risposte?stato=verificata")->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('risposte.0.id', $verificata->id)
            ->assertJsonPath('risposte.0.stato', 'verificata')->assertJsonMissingPath('risposte.0.nota_interna');
        $this->leggi("moduli/{$modulo->id}/risposte?stato=inesistente")->assertUnprocessable();
    }

    public function test_risposte_ai_moduli_finche_sono_conservate(): void
    {
        $risposta = $this->risposta();
        $modulo = ModuloOnline::query()->withoutGlobalScopes()->findOrFail($risposta->modulo_id);
        $scaduta = $this->risposta($modulo, ['elimina_il' => now()->subMinute()]);
        $altrui = $this->risposta($this->modulo($this->altra));

        $elenco = $this->leggi('moduli')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('moduli.0.risposte', 1)->assertJsonPath('moduli.0.campi.0.etichetta', 'Taglia');
        $this->assertStringNotContainsString((string) $modulo->invito, (string) $elenco->getContent());
        $this->leggi("moduli/{$modulo->id}/risposte")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('risposte.0.id', $risposta->id);
        $this->leggi("moduli/{$modulo->id}/risposte/{$risposta->id}")->assertOk()->assertJsonPath('risposta.dati', [['id' => 'c0000000a', 'etichetta' => 'Taglia', 'tipo' => 'text', 'valore' => 'M']]);
        $this->leggi("moduli/{$modulo->id}/risposte/{$scaduta->id}")->assertNotFound();
        $this->leggi("moduli/{$altrui->modulo_id}/risposte")->assertNotFound();
        $this->leggi("moduli/{$altrui->modulo_id}/risposte/{$altrui->id}")->assertNotFound();
        // La risposta c'è, ma è di un altro modulo
        $this->leggi('moduli/'.$this->modulo($this->associazione)->id.'/risposte/'.$risposta->id)->assertNotFound();
    }

    public function test_la_documentazione_descrive_le_risposte_vere(): void
    {
        Donazione::factory()->create(['associazione_id' => $this->associazione->id]);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $prenotazione = Prenotazione::factory()->create(['evento_id' => $evento->id]);
        $risposta = $this->risposta();
        $modulo = $risposta->modulo_id;

        // [indirizzo nella documentazione, indirizzo vero, voce della risposta, filtri]
        foreach ([
            ['/donazioni', 'donazioni', 'donazioni', ['stato', 'associazione_id', 'page', 'limit']],
            ['/donazioni/{id}', 'donazioni/'.Donazione::query()->withoutGlobalScopes()->value('id'), 'donazione', []],
            ['/prenotazioni', 'prenotazioni', 'prenotazioni', ['stato', 'evento_id', 'associazione_id', 'page', 'limit']],
            ['/prenotazioni/{id}', 'prenotazioni/'.$prenotazione->id, 'prenotazione', []],
            ['/moduli', 'moduli', 'moduli', ['associazione_id', 'page', 'limit']],
            ['/moduli/{id}/risposte', "moduli/{$modulo}/risposte", 'risposte', ['page', 'limit']],
            ['/moduli/{id}/risposte/{risposta}', "moduli/{$modulo}/risposte/{$risposta->id}", 'risposta', []],
        ] as [$indirizzo, $vero, $voce, $filtri]) {
            $this->assertDocumentata($indirizzo, $voce, (array) $this->leggi($vero)->assertOk()->json(), $filtri);
        }
    }

    public function test_ogni_dato_vuole_il_suo_permesso(): void
    {
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'poco', 'nome' => 'Poco', 'permessi' => ['eventi:read', 'soci:read'], 'attiva' => true]);
        $risposta = $this->risposta();

        foreach (['quote/dettaglio/'.$risposta->id, 'donazioni', 'donazioni/'.$risposta->id, 'prenotazioni', 'prenotazioni/'.$risposta->id, 'moduli', "moduli/{$risposta->modulo_id}/risposte", "moduli/{$risposta->modulo_id}/risposte/{$risposta->id}"] as $percorso) {
            $this->leggi($percorso, 'poco')->assertForbidden();
        }
        foreach (['prenotazioni', 'moduli'] as $percorso) {
            $this->postJson('/api/v1/'.$percorso, [], ['X-API-Key' => 'prova'])->assertStatus(405)->assertJsonPath('code', 'method_not_allowed');
        }
    }

    /** Le stesse regole delle pagine del gestionale. */
    public function test_con_un_token_i_dati_personali_dipendono_da_chi_lo_possiede(): void
    {
        $this->seed(RolesSeeder::class);
        $donazione = Donazione::factory()->create(['associazione_id' => $this->associazione->id, 'donatore_nome' => 'Ada Rossi', 'donatore_email' => 'ada@example.com', 'donatore_codice_fiscale' => 'RSSMRA85T10A562S']);
        $prenotazione = Prenotazione::factory()->create(['evento_id' => Evento::factory()->create(['associazione_id' => $this->associazione->id])->id]);
        $prenotazione->partecipanti()->create(['associazione_id' => $this->associazione->id, 'posto' => 1, 'nome' => 'Leo', 'cognome' => 'Blu', 'codice_fiscale' => 'RSSMRA85T10A562S']);
        $leggi = function (string ...$permessi) use ($donazione, $prenotazione): array {
            $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
            $utente->syncRoles([]);
            $utente->givePermissionTo($permessi);
            $token = ['Authorization' => 'Bearer '.$utente->createToken('Mio', ['donazioni:read', 'prenotazioni:read'])->plainTextToken];
            $this->app['auth']->forgetGuards();
            $d = $this->getJson('/api/v1/donazioni/'.$donazione->id, $token)->assertOk()->json('donazione');
            $elenco = $this->getJson('/api/v1/donazioni', $token)->assertOk()->json('donazioni.0');
            $this->assertSame($d, $elenco);

            return [$d['donatore_nome'], $d['donatore_email'], $d['donatore_codice_fiscale'], $this->getJson('/api/v1/prenotazioni/'.$prenotazione->id, $token)->assertOk()->json('prenotazione.partecipanti.0.nome')];
        };

        $this->assertSame(['Ada Rossi', null, null, null], $leggi('economia.view', 'eventi.view'));
        $this->assertSame(['Ada Rossi', 'ada@example.com', 'RSSMRA85T10A562S', 'Leo'], $leggi('economia.view', 'eventi.view', 'eventi.update', 'soci.view'));
    }

    public function test_chi_e_limitato_a_una_sede_non_legge_i_dati_di_tutte(): void
    {
        $this->seed(RolesSeeder::class);
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles(['operatore']);
        $utente->givePermissionTo('economia.view', 'comunicazione.update', 'eventi.view');
        foreach (['donazioni:read', 'moduli.risposte:read', 'prenotazioni:read'] as $permesso) {
            $this->assertTrue(AuthenticateApiV1::proprietarioHaPermesso($utente, $permesso), $permesso);
        }

        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
        $utente->sedi()->sync([$sede->id]);
        $utente->forceFill(['limitato_sedi' => true])->save();
        $utente = Utente::query()->withoutGlobalScopes()->findOrFail($utente->id);

        $this->assertFalse(AuthenticateApiV1::proprietarioHaPermesso($utente, 'donazioni:read'));
        $this->assertFalse(AuthenticateApiV1::proprietarioHaPermesso($utente, 'moduli.risposte:read'));
        // Le prenotazioni sono già filtrate per sede dell'evento
        $this->assertTrue(AuthenticateApiV1::proprietarioHaPermesso($utente, 'prenotazioni:read'));
        $altraSede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Altra']);
        $eventi = array_map(fn (Sede $s): Evento => Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $s->id]), [$sede, $altraSede]);
        [$mia] = array_map(fn (Evento $e): Prenotazione => Prenotazione::factory()->create(['evento_id' => $e->id]), $eventi);
        $token = $utente->createToken('Mio', ['prenotazioni:read'])->plainTextToken;
        $this->assertSame([$mia->id], $this->getJson('/api/v1/prenotazioni', ['Authorization' => 'Bearer '.$token])->assertOk()->json('prenotazioni.*.id'));
    }
}

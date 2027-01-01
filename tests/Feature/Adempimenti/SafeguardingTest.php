<?php

namespace Tests\Feature\Adempimenti;

use App\Models\DocumentoSafeguarding;
use App\Models\ResponsabileSafeguarding;
use App\Models\SegnalazioneSafeguarding;
use App\Models\Utente;
use App\Notifications\Adempimenti\SegnalazioneRicevutaNotification;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

class SafeguardingTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        config(['honeypot.enabled' => false]);
    }

    private function comeStaff(Utente $utente): static
    {
        return $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id]);
    }

    public function test_solo_per_le_asd(): void
    {
        $this->comeStaff($this->admin)->get(route('safeguarding.index'))->assertNotFound();
        $this->get(route('pubblico.safeguarding.show', $this->associazione->slug))->assertNotFound();
    }

    public function test_nomina_documenti_e_pagina_pubblica(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $this->comeStaff($this->admin)->get(route('safeguarding.index'))->assertOk()->assertSee('Nessun responsabile in carica');
        $this->get(route('pubblico.safeguarding.show', $this->associazione->slug))->assertNotFound();

        $this->comeStaff($this->admin);
        $dati = ['nome' => 'Ada Neri', 'email' => 'ada@example.com', 'nominato_il' => OraItaliana::giorno()->subDays(10)->toDateString(), 'casellario_il' => OraItaliana::giorno()->subYear()->toDateString()];
        $estraneo = Utente::factory()->create();
        $this->post(route('safeguarding.responsabile.store'), ['utente_id' => $estraneo->id] + $dati)->assertSessionHasErrors('utente_id');
        $this->post(route('safeguarding.responsabile.store'), $dati)->assertSessionHasNoErrors();
        $this->get(route('safeguarding.index'))->assertSee('Manca il certificato del casellario')->assertSee('Nomina non ancora comunicata');

        $this->post(route('safeguarding.documenti.store'), ['tipo' => 'codice', 'adottato_il' => '2026-01-10'])->assertSessionHasNoErrors();
        $documento = DocumentoSafeguarding::query()->firstOrFail();
        $this->assertSame('2030-01-10', $documento->rivedere_entro?->toDateString());
        $pagina = route('pubblico.safeguarding.show', $this->associazione->slug);
        // Senza un utente collegato il modulo resta spento
        $this->get($pagina)->assertOk()->assertSee('Ada Neri')->assertDontSee('Codice di condotta')->assertDontSee('Invia una segnalazione');
        $this->post(route('pubblico.safeguarding.store', $this->associazione->slug), ['testo' => str_repeat('x', 30)])->assertNotFound();
        $this->post(route('safeguarding.documenti.pubblica', $documento))->assertSessionHasNoErrors();
        $this->get($pagina)->assertSee('Codice di condotta');

        // Un errore nella nomina non finisce nel modulo di chi è in carica
        $this->from(route('safeguarding.index'))->followingRedirects()
            ->post(route('safeguarding.responsabile.store'), ['modulo' => 'nomina', 'nome' => 'Zeno Alt', 'email' => 'no', 'nominato_il' => OraItaliana::oggi()->toDateString()])
            ->assertSee('id="n-nome" name="nome" value="Zeno Alt"', false)->assertSee('id="r-nome" name="nome" value="Ada Neri"', false);
        // Nello scadenzario solo l'ultima versione
        DocumentoSafeguarding::create(['associazione_id' => $this->associazione->id, 'tipo' => 'codice', 'adottato_il' => '2026-11-01', 'rivedere_entro' => '2030-11-01']);
        $this->assertCount(1, DocumentoSafeguarding::scadenze(Carbon::parse('2030-01-01'), Carbon::parse('2030-12-31')));

        // Una nuova nomina chiude la precedente
        $this->post(route('safeguarding.responsabile.store'), ['nome' => 'Ugo Bo', 'nominato_il' => OraItaliana::oggi()->toDateString()] + $dati)->assertSessionHasNoErrors();
        $this->assertSame('Ugo Bo', ResponsabileSafeguarding::inCarica($this->associazione->id)?->nome);
        $this->assertSame(1, ResponsabileSafeguarding::query()->whereNull('cessato_il')->count());
        $this->delete(route('safeguarding.documenti.destroy', $documento))->assertSessionHasNoErrors();
    }

    public function test_la_segnalazione_la_legge_solo_il_responsabile_a_cui_e_inviata(): void
    {
        Notification::fake();
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $responsabile = $this->creaUtenteSenzaPermessi();
        $incarico = ResponsabileSafeguarding::create(['associazione_id' => $this->associazione->id, 'utente_id' => $responsabile->id, 'nome' => 'Ada', 'email' => 'ada@example.com', 'nominato_il' => OraItaliana::giorno()->subMonth()]);

        $slug = $this->associazione->slug;
        $codice = $this->post(route('pubblico.safeguarding.store', $slug), ['testo' => 'Ho visto un comportamento grave negli spogliatoi.'])->assertSessionHasNoErrors()->getSession()->get('codice');
        Notification::assertSentTo($responsabile, SegnalazioneRicevutaNotification::class);

        // Cifrata nel database, senza copia nel registro delle modifiche né codice in chiaro
        $riga = DB::table('segnalazioni_safeguarding')->first();
        $this->assertStringNotContainsString('spogliatoi', $riga->testo);
        $this->assertStringNotContainsString(str_replace('-', '', $codice), json_encode($riga));
        $this->assertStringNotContainsString('spogliatoi', DB::table('activity_log')->get()->toJson());

        $superAdmin = Utente::factory()->superAdmin()->create();
        foreach ([$this->admin, $superAdmin] as $altro) {
            $this->comeStaff($altro)->get(route('safeguarding.segnalazioni'))->assertForbidden();
        }
        $segnalazione = SegnalazioneSafeguarding::allTenants()->firstOrFail();
        $this->comeStaff($this->admin)->put(route('safeguarding.segnalazioni.update', $segnalazione), ['stato' => 'chiusa'])->assertForbidden();
        $this->comeStaff($responsabile)->get(route('safeguarding.segnalazioni'))->assertOk()->assertSee('spogliatoi');
        $this->put(route('safeguarding.segnalazioni.update', $segnalazione), ['stato' => 'in_corso', 'risposta' => 'Ti ringrazio, me ne occupo.', 'note' => 'Sentire il mister'])->assertSessionHasNoErrors();

        // Chi ha segnalato legge la risposta con il codice, ma non le note
        $this->post(route('pubblico.safeguarding.segui', $slug), ['codice' => strtolower($codice)])->assertOk()->assertSee('me ne occupo')->assertDontSee('mister');
        $this->post(route('pubblico.safeguarding.segui', $slug), ['codice' => 'AAAA-BBBB'])->assertOk()->assertSee('Nessuna segnalazione con questo codice');

        // Chi si nomina dopo non apre le vecchie; le riceve solo se il responsabile gliele passa
        $this->comeStaff($this->admin)->put(route('safeguarding.responsabile.update', $incarico), ['utente_id' => $this->admin->id, 'nome' => 'Ada', 'email' => 'ada@example.com', 'nominato_il' => OraItaliana::giorno()->subMonth()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame($responsabile->id, $incarico->fresh()->utente_id);
        $this->post(route('safeguarding.responsabile.store'), ['utente_id' => $this->admin->id, 'nome' => 'Admin', 'email' => 'admin@example.com', 'nominato_il' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors();
        $this->get(route('safeguarding.segnalazioni'))->assertOk()->assertDontSee('spogliatoi');
        $this->post(route('safeguarding.segnalazioni.passa', $segnalazione))->assertForbidden();
        $nuovo = ResponsabileSafeguarding::inCarica($this->associazione->id);
        $this->comeStaff($responsabile)->post(route('safeguarding.segnalazioni.passa', $segnalazione), ['responsabile_id' => $incarico->id, 'utente_id' => $responsabile->id])->assertConflict();
        $this->post(route('safeguarding.segnalazioni.passa', $segnalazione), ['responsabile_id' => $nuovo->id, 'utente_id' => $nuovo->utente_id])->assertRedirect(route('safeguarding.segnalazioni'));
        // Senza permessi di configurazione, ma con la voce di menu
        $this->get(route('dashboard'))->assertSee('Segnalazioni riservate');
        $this->get(route('safeguarding.segnalazioni'))->assertOk()->assertDontSee(route('safeguarding.index').'"', false)->assertDontSee('spogliatoi');
        $this->comeStaff($this->admin)->get(route('safeguarding.segnalazioni'))->assertSee('spogliatoi');

        // Eliminato l'utente, l'incarico con segnalazioni non si riassegna
        $nuovo->update(['utente_id' => null]);
        $this->put(route('safeguarding.responsabile.update', $nuovo), ['utente_id' => $this->admin->id, 'nome' => 'Admin', 'email' => 'admin@example.com', 'nominato_il' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors();
        $this->assertNull($nuovo->fresh()->utente_id);

        // Fra un incarico e l'altro chi ha segnalato legge ancora la risposta
        $nuovo->update(['cessato_il' => OraItaliana::giorno()]);
        $this->get(route('pubblico.safeguarding.show', $slug))->assertOk()->assertSee('un responsabile in carica. Se hai già inviato')->assertDontSee('Invia una segnalazione');
        $this->post(route('pubblico.safeguarding.segui', $slug), ['codice' => $codice])->assertOk()->assertSee('me ne occupo');
        $this->post(route('pubblico.safeguarding.store', $slug), ['testo' => str_repeat('x', 30)])->assertNotFound();

        // Il casellario non lo vede chi ha solo la lettura
        $lettore = $this->creaUtenteSenzaPermessi();
        $lettore->givePermissionTo('struttura.view');
        $this->comeStaff($lettore)->get(route('allegati.index', ['responsabile-safeguarding', $incarico]))->assertForbidden();
    }
}

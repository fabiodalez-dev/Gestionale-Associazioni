<?php

namespace Tests\Feature\Email;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\ComunicazioneProgrammata;
use App\Models\Corso;
use App\Models\EmailQueue;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\IscrizioneCorso;
use App\Models\Prenotazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Squadra;
use App\Models\SquadraMembro;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Tutela;
use App\Services\Email\DestinatariIscritti;
use App\Services\Email\RecipientSelector;
use Tests\Concerns\ModalitaAsd;

/** «Scrivi agli iscritti» di un corso, un evento, una squadra o un turno. */
class ScriviAgliIscrittiTest extends EmailTestCase
{
    use ModalitaAsd;

    private Corso $corso;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 08:00:00');
        $this->configuraSmtp();
        $this->attivaAsd($this->associazione);
        $this->corso = Corso::create(['associazione_id' => $this->associazione->id, 'nome' => 'Yoga dolce', 'stato' => Corso::STATO_ATTIVO]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param  array<string, mixed>  $dati */
    private function socio(string $nome, array $dati = []): Socio
    {
        return Socio::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => $nome, 'cognome' => 'Prova', 'email' => strtolower($nome).'@example.com', 'stato' => 'Attivo', 'data_nascita' => '1980-01-01', 'tutore_email' => null]);
    }

    private function iscrivi(Socio $socio, string $stato = IscrizioneCorso::STATO_ATTIVA): void
    {
        IscrizioneCorso::create(['associazione_id' => $this->associazione->id, 'corso_id' => $this->corso->id, 'socio_id' => $socio->id, 'stato' => $stato, 'data_iscrizione' => '2027-01-10']);
    }

    /**
     * @param  list<string>|null  $sedi
     * @return list<string>
     */
    private function indirizzi(string $tipo, string $id, ?array $sedi = null): array
    {
        $email = array_column(app(DestinatariIscritti::class)->elenco($this->associazione->id, $tipo, $id, $sedi), 'email');
        sort($email);
        $this->assertSame(count($email), app(RecipientSelector::class)->count($this->associazione->id, $tipo, $id, $sedi));

        return $email;
    }

    /** @param  array<string, mixed>  $dati */
    private function evento(array $dati = []): Evento
    {
        return Evento::factory()->pubblicato()->create($dati + ['associazione_id' => $this->associazione->id, 'titolo' => 'Gita al lago', 'data_evento' => '2027-03-20 09:00:00']);
    }

    private function prenota(Evento $evento, string $email, string $stato = Prenotazione::STATO_CONFERMATA, ?Socio $socio = null): Account
    {
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => $email, 'nome' => 'Ospite', 'cognome' => 'Esterno', 'socio_id' => $socio?->id]);
        Prenotazione::factory()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'account_id' => $account->id, 'stato' => $stato]);

        return $account;
    }

    public function test_corso_solo_chi_e_iscritto_adesso(): void
    {
        $this->iscrivi($this->socio('Anna'));
        // Un avviso di servizio arriva anche a chi non vuole le comunicazioni
        $this->iscrivi($this->socio('Bea', ['email_opt_out' => true]));
        $this->iscrivi($this->socio('Ritirata'), IscrizioneCorso::STATO_RITIRATA);
        $this->iscrivi($this->socio('Coda'), IscrizioneCorso::STATO_LISTA_ATTESA);
        $this->iscrivi($this->socio('Radiata', ['stato' => Socio::STATO_RADIATO]));
        $this->iscrivi($this->socio('Senza', ['email' => null]));
        $this->iscrivi($this->socio('Rotta', ['email_errori' => Socio::EMAIL_ERRORI_MASSIMI]));
        $cestinata = $this->socio('Cestinata');
        $this->iscrivi($cestinata);
        $cestinata->delete();
        $this->socio('Estranea');

        $this->assertSame(['anna@example.com', 'bea@example.com'], $this->indirizzi('corso', $this->corso->id));
    }

    public function test_minorenni_si_scrive_a_chi_ne_ha_la_tutela(): void
    {
        $figlio = fn (string $nome, array $dati = []) => tap($this->socio($nome, $dati + ['data_nascita' => '2016-05-05']), fn (Socio $s) => $this->iscrivi($s));
        $figlio('Ugo', ['tutore_email' => 'mamma@example.com']);
        $seguito = $figlio('Pia', ['email' => null]);
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'papa@example.com']);
        Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $account->id, 'socio_id' => $seguito->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now()]);
        // Nessun tutore indicato: resta la sua email
        $figlio('Leo');
        // Da adulti il vecchio tutore non c'entra più
        $this->iscrivi($this->socio('Max', ['tutore_email' => 'nonno@example.com']));

        $this->assertSame(['leo@example.com', 'mamma@example.com', 'max@example.com', 'papa@example.com'], $this->indirizzi('corso', $this->corso->id));
    }

    public function test_chi_ha_perso_la_tutela_non_riceve_piu_nulla(): void
    {
        $tutela = function (Socio $figlio, string $email, array $dati = []): void {
            $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => $email]);
            Tutela::create($dati + ['associazione_id' => $this->associazione->id, 'account_id' => $account->id, 'socio_id' => $figlio->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now()]);
        };
        $figlio = fn (string $nome, array $dati) => tap($this->socio($nome, $dati + ['data_nascita' => '2016-05-05']), fn (Socio $s) => $this->iscrivi($s));

        // La scheda porta ancora l'indirizzo di chi non ha più la tutela: si scrive a chi ce l'ha oggi
        $affidato = $figlio('Ivo', ['tutore_email' => 'ex@example.com', 'email' => 'ex@example.com']);
        $tutela($affidato, 'ex@example.com', ['revocata_at' => now()]);
        $tutela($affidato, 'nuova@example.com');
        // Scaduta e senza nessun altro: non si scrive a nessuno, nemmeno se è finita nell'email del minorenne
        $solo = $figlio('Eva', ['tutore_email' => 'scaduto@example.com', 'email' => 'scaduto@example.com']);
        $tutela($solo, 'scaduto@example.com', ['valida_al' => '2027-02-01']);
        // Una tutela finita non toglie l'indirizzo di chi la esercita ancora
        $due = $figlio('Tea', ['tutore_email' => 'Madre@example.com']);
        $tutela($due, 'padre@example.com', ['revocata_at' => now()]);
        $tutela($due, 'madre@example.com');

        $this->assertSame(['Madre@example.com', 'nuova@example.com'], $this->indirizzi('corso', $this->corso->id));
    }

    public function test_prenotazione_di_un_minorenne_scrive_a_chi_ha_la_tutela_oggi(): void
    {
        $evento = $this->evento();
        $prenotato = function (string $nome, string $email, ?string $revocata, array $dati = []) use ($evento): Socio {
            $figlio = $this->socio($nome, $dati + ['data_nascita' => '2016-05-05', 'email' => null]);
            $account = $this->prenota($evento, $email);
            Prenotazione::allTenants()->where('account_id', $account->id)->update(['socio_tutelato_id' => $figlio->id]);
            Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $account->id, 'socio_id' => $figlio->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now(), 'revocata_at' => $revocata]);

            return $figlio;
        };
        $prenotato('Zoe', 'mamma.zoe@example.com', null);
        // Ha prenotato quando aveva la tutela, poi l'ha persa
        $ceduto = $prenotato('Ben', 'ex.ben@example.com', '2027-02-10');
        $nuova = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'nuova.ben@example.com']);
        Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $nuova->id, 'socio_id' => $ceduto->id, 'valida_dal' => '2027-02-10', 'verificata_at' => now()]);
        $prenotato('Lia', 'ex.lia@example.com', '2027-02-10');

        $this->assertSame(['mamma.zoe@example.com', 'nuova.ben@example.com'], $this->indirizzi('evento', $evento->id));
        // Chi segue la sede dell'evento raggiunge anche i minorenni di un'altra sede, come gli altri prenotati
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $evento->update(['sede_id' => $sede->id]);
        $this->assertSame(['mamma.zoe@example.com', 'nuova.ben@example.com'], $this->indirizzi('evento', $evento->id, [$sede->id]));
    }

    public function test_evento_partecipanti_e_prenotazioni_una_volta_sola(): void
    {
        $evento = $this->evento();
        foreach (['Si' => EventoPartecipante::STATO_CONFERMATO, 'Forse' => EventoPartecipante::STATO_FORSE, 'No' => EventoPartecipante::STATO_NON_PARTECIPA] as $nome => $stato) {
            $soci[$nome] = $this->socio($nome);
            EventoPartecipante::create(['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'socio_id' => $soci[$nome]->id, 'stato_partecipazione' => $stato]);
        }
        $this->prenota($evento, 'esterno@example.com');
        $this->prenota($evento, 'acconto@example.com', Prenotazione::STATO_ACCONTO_PAGATO);
        $this->prenota($evento, 'SI@example.com', socio: $soci['Si']);
        foreach ([Prenotazione::STATO_ANNULLATA, Prenotazione::STATO_LISTA_ATTESA, Prenotazione::STATO_IN_APPROVAZIONE, Prenotazione::STATO_IN_ATTESA_PAGAMENTO] as $i => $stato) {
            $this->prenota($evento, "no{$i}@example.com", $stato);
        }
        $this->prenota($evento, 'spento@example.com')->update(['attivo' => false]);
        $this->prenota($evento, 'cancellato@example.com')->delete();
        // Ha cambiato email e non l'ha ancora confermata: potrebbe essere di un'altra persona
        $this->prenota($evento, 'nuovo-indirizzo@example.com')->forceFill(['email_verified_at' => null])->save();

        $this->assertSame(['acconto@example.com', 'esterno@example.com', 'forse@example.com', 'si@example.com'], $this->indirizzi('evento', $evento->id));
        $evento->delete();
        $this->assertSame([], $this->indirizzi('evento', $evento->id));
    }

    public function test_lezione_chi_frequenta_quel_giorno(): void
    {
        $this->iscrivi($this->socio('Anna'));
        $finita = $this->socio('Finita');
        $this->iscrivi($finita);
        IscrizioneCorso::query()->where('socio_id', $finita->id)->update(['data_fine' => '2027-03-10']);
        $lezione = $this->evento(['corso_id' => $this->corso->id]);

        $this->assertSame(['anna@example.com'], $this->indirizzi('evento', $lezione->id));
    }

    public function test_squadra_e_turno(): void
    {
        $squadra = Squadra::create(['associazione_id' => $this->associazione->id, 'nome' => 'Under 15']);
        foreach (['Atleta' => SquadraMembro::ATLETA, 'Mister' => SquadraMembro::ALLENATORE] as $nome => $ruolo) {
            SquadraMembro::create(['associazione_id' => $this->associazione->id, 'squadra_id' => $squadra->id, 'socio_id' => $this->socio($nome)->id, 'ruolo' => $ruolo]);
        }
        $this->assertSame(['atleta@example.com', 'mister@example.com'], $this->indirizzi('squadra', $squadra->id));

        $turno = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Banco alimentare']);
        foreach (['Pronta' => TurnoAssegnazione::STATO_CONFERMATO, 'Proposta' => TurnoAssegnazione::STATO_PROPOSTO, 'Rinuncia' => TurnoAssegnazione::STATO_RINUNCIATO] as $nome => $stato) {
            TurnoAssegnazione::create(['associazione_id' => $this->associazione->id, 'turno_id' => $turno->id, 'socio_id' => $this->socio($nome)->id, 'stato' => $stato]);
        }
        $this->assertSame(['pronta@example.com', 'proposta@example.com'], $this->indirizzi('turno', $turno->id));

        $this->get(route('squadre.show', $squadra))->assertOk()->assertSee('Scrivi alla squadra')->assertSee(e(route('comunicazioni.index', ['a' => 'squadra', 'id' => $squadra->id])), false);
        $this->get(route('turni.show', $turno))->assertOk()->assertSee('Scrivi ai volontari');
    }

    public function test_dal_pulsante_all_invio(): void
    {
        $evento = $this->evento();
        $this->prenota($evento, 'esterno@example.com');
        foreach ([route('eventi.prenotazioni.index', $evento), route('eventi.partecipanti.index', $evento)] as $pagina) {
            $this->get($pagina)->assertOk()->assertSee('Scrivi agli iscritti');
        }
        $this->get(route('corsi.show', $this->corso))->assertOk()->assertSee(e(route('comunicazioni.index', ['a' => 'corso', 'id' => $this->corso->id])), false);

        $this->get(route('comunicazioni.index', ['a' => 'evento', 'id' => $evento->id]))->assertOk()
            ->assertSee('Gita al lago')->assertSee('avviso di servizio')->assertSee('senza essere socio')->assertSee('<option value="evento" selected>', false)->assertViewHas('recipientCount', 1);
        $this->get(route('comunicazioni.index'))->assertOk()->assertDontSee('avviso di servizio')->assertViewHas('iscritti', null);
        $this->getJson(route('comunicazioni.count', ['recipient_type' => 'evento', 'recipient_filter_id' => $evento->id]))->assertJson(['count' => 1]);

        $this->post(route('comunicazioni.store'), ['subject' => 'Ritrovo per {NOME}', 'corpo_html' => '<p>{NOME} {COGNOME} {EMAIL} n. {NUMERO_SOCIO}.</p>', 'recipient_type' => 'evento', 'recipient_filter_id' => $evento->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $email = EmailQueue::query()->sole();
        $this->assertSame(['esterno@example.com', 'Ospite Esterno', 'Ritrovo per Ospite', null], [$email->to_email, $email->to_name, $email->subject, $email->socio_id]);
        $this->assertStringContainsString('Ospite Esterno esterno@example.com n. .', $email->body_html);
        $this->assertStringNotContainsString('disiscri', strtolower($email->body_html));
    }

    public function test_due_fratelli_un_messaggio_solo_se_il_testo_e_uguale(): void
    {
        foreach (['Ugo', 'Pia'] as $nome) {
            $this->iscrivi($this->socio($nome, ['data_nascita' => '2016-05-05', 'tutore_email' => 'mamma@example.com']));
        }
        $manda = fn (string $testo) => $this->post(route('comunicazioni.store'), ['subject' => 'Avviso', 'corpo_html' => $testo, 'recipient_type' => 'corso', 'recipient_filter_id' => $this->corso->id])->assertSessionHasNoErrors();
        $manda('<p>Domani niente lezione.</p>')->assertSessionHas('success', '1 email accodate con successo! Verranno inviate dalla coda di invio.');
        $this->assertSame(1, EmailQueue::query()->count());
        $manda('<p>{NOME} porti le scarpe.</p>');
        $this->assertSame(3, EmailQueue::query()->count());
    }

    public function test_programmato_i_destinatari_sono_quelli_del_momento(): void
    {
        $this->iscrivi($this->socio('Anna'));
        $programma = fn (string $quando) => $this->actingAs($this->admin)->post(route('comunicazioni.store'), ['subject' => 'Avviso', 'corpo_html' => '<p>Ciao</p>', 'recipient_type' => 'corso', 'recipient_filter_id' => $this->corso->id, 'invia_dal' => $quando])->assertSessionHasNoErrors();
        $programma('2027-03-10T09:00');
        $programma('2027-03-20T09:00');
        $this->get(route('programmate.index'))->assertOk()->assertSee('Iscritti al corso: Yoga dolce');
        $this->get(route('programmate.edit', ComunicazioneProgrammata::query()->first()))->assertOk()->assertSee('avviso di servizio')->assertSee('Yoga dolce');
        $this->iscrivi($this->socio('Dopo'));

        $this->travelTo('2027-03-10 08:05:00');
        auth()->logout();
        $this->artisan('comunicazioni:invia-programmate')->assertSuccessful();
        $this->assertEqualsCanonicalizing(['anna@example.com', 'dopo@example.com'], EmailQueue::query()->pluck('to_email')->all());

        // Corso eliminato: non parte e dice perché
        $this->corso->delete();
        $this->travelTo('2027-03-20 08:05:00');
        $this->artisan('comunicazioni:invia-programmate');
        $this->assertSame(2, EmailQueue::query()->count());
        $this->assertStringContainsString('Il corso, l\'evento', (string) ComunicazioneProgrammata::query()->where('stato', ComunicazioneProgrammata::STATO_NON_INVIATA)->sole()->motivo);
    }

    public function test_altra_associazione_permessi_e_dati_inventati(): void
    {
        $altra = Associazione::factory()->create();
        $suo = Evento::factory()->create(['associazione_id' => $altra->id]);
        $dati = ['subject' => 'Avviso', 'corpo_html' => '<p>Ciao</p>'];
        foreach ([['evento', $suo->id], ['corso', $suo->id], ['turno', null], ['volontari', $this->corso->id]] as [$tipo, $id]) {
            $this->post(route('comunicazioni.store'), $dati + ['recipient_type' => $tipo, 'recipient_filter_id' => $id])->assertSessionHasErrors();
        }
        $this->get(route('comunicazioni.index', ['a' => 'evento', 'id' => $suo->id]))->assertOk()->assertViewHas('iscritti', null);
        $this->get(route('comunicazioni.index', ['a' => ['x'], 'id' => ['y']]))->assertOk();
        $this->getJson(route('comunicazioni.count', ['recipient_type' => 'evento', 'recipient_filter_id' => $suo->id]))->assertJson(['count' => 0]);
        // Un socio di un'altra associazione non entra nemmeno con una riga sbagliata
        $this->assertSame([], app(DestinatariIscritti::class)->elenco($altra->id, 'corso', $this->corso->id));

        $lettore = $this->creaOperatore();
        $lettore->syncRoles(['consigliere']);
        $this->actingAs($lettore)->get(route('corsi.show', $this->corso))->assertDontSee('Scrivi agli iscritti');
        $this->post(route('comunicazioni.store'), $dati + ['recipient_type' => 'corso', 'recipient_filter_id' => $this->corso->id])->assertForbidden();
        $this->assertSame(0, EmailQueue::query()->count());
    }

    public function test_chi_vede_una_sede_raggiunge_solo_quella(): void
    {
        [$mia, $altra] = array_map(fn (string $n): Sede => Sede::create(['associazione_id' => $this->associazione->id, 'nome' => $n]), ['Mia', 'Altra']);
        $this->iscrivi($this->socio('Qui', ['sede_id' => $mia->id]));
        $this->iscrivi($this->socio('La', ['sede_id' => $altra->id]));
        $this->assertSame(['qui@example.com'], $this->indirizzi('corso', $this->corso->id, [$mia->id]));

        $evento = $this->evento(['sede_id' => $mia->id]);
        $this->prenota($evento, 'esterno@example.com');
        $this->assertSame(['esterno@example.com'], $this->indirizzi('evento', $evento->id, [$mia->id]));
        $this->assertSame([], $this->indirizzi('evento', $evento->id, [$altra->id]));

        $limitato = $this->creaOperatore();
        $limitato->sedi()->sync([$mia->id]);
        $limitato->forceFill(['limitato_sedi' => true])->save();
        $limitato->givePermissionTo(['email.view', 'email.create']);
        $this->actingAs($limitato->fresh());
        $this->post(route('comunicazioni.store'), ['subject' => 'Avviso', 'corpo_html' => '<p>Ciao</p>', 'recipient_type' => 'evento', 'recipient_filter_id' => $evento->id])->assertSessionHasNoErrors();
        $this->assertSame(['esterno@example.com'], EmailQueue::query()->withoutGlobalScopes()->pluck('to_email')->all());
        $lontano = $this->evento(['sede_id' => $altra->id]);
        $this->post(route('comunicazioni.store'), ['subject' => 'Avviso', 'corpo_html' => '<p>Ciao</p>', 'recipient_type' => 'evento', 'recipient_filter_id' => $lontano->id])->assertSessionHasErrors('recipient_filter_id');
    }

    public function test_le_pagine_di_disiscrizione_lo_dicono(): void
    {
        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id, 'email_opt_out_token' => str_repeat('a', 64)]);
        $link = route('email.unsubscribe.show', ['socio' => $socio->id, 'token' => $socio->email_opt_out_token]);
        $this->get($link)->assertOk()->assertSee('arrivano lo stesso');
        $this->post(route('email.unsubscribe.confirm', ['socio' => $socio->id, 'token' => $socio->email_opt_out_token]), ['confirm_unsubscribe' => 1])->assertOk()->assertSee('salvo gli avvisi');
    }
}

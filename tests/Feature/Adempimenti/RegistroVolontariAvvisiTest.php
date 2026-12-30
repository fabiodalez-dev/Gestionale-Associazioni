<?php

namespace Tests\Feature\Adempimenti;

use App\Models\Associazione;
use App\Models\Cessazione;
use App\Models\PolizzaVolontari;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Notifications\VolontariTurni\CandidaturaTurnoNotification;
use App\Services\VolontariTurni\RegistroVolontari;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Registro dei volontari a confronto con turni, soci volontari e cessazioni (#381). */
class RegistroVolontariAvvisiTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private const FUORI = 'Non iscritto nel registro dei volontari';

    private const CF = 'RSSMRA80A01H501U';

    private Socio $ada;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-22 10:00:00');
        $this->configuraTenant();
        $this->come($this->admin);
        $this->ada = $this->volontario('Ada', 'S1');
    }

    private function come(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param  array<string, mixed>  $altro */
    private function volontario(string $nome, string $numero, array $altro = []): Socio
    {
        return $this->creaSocio($altro + ['nome' => $nome, 'cognome' => 'Neri', 'numero_socio' => $numero, 'stato' => Socio::STATO_ATTIVO, 'volontario_attivo' => true, 'codice_fiscale' => null, 'password_hash' => 'segreta-123']);
    }

    /** @param  array<string, mixed>  $altro */
    private function riga(?Socio $socio, array $altro = []): VolontarioRegistro
    {
        return VolontarioRegistro::create($altro + ['associazione_id' => $this->associazione->id, 'socio_id' => $socio?->id, 'numero' => 1 + (int) VolontarioRegistro::query()->max('numero'),
            'nome' => 'Ada', 'cognome' => 'Neri', 'residenza' => 'Modena', 'iniziato_il' => '2026-01-10']);
    }

    private function turno(string $giorno = '2026-12-28'): Turno
    {
        return Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => $giorno, 'stato' => Turno::STATO_APERTO]);
    }

    /** @return array<string, string> */
    private function avvisi(Turno $turno, Socio ...$soci): array
    {
        return app(RegistroVolontari::class)->perTurno($turno, array_column($soci, 'id'));
    }

    public function test_nel_turno_conta_il_giorno_del_turno(): void
    {
        $turno = $this->turno();
        // Chi non usa il registro non vede avvisi; una polizza basta per dire che lo usa
        $this->assertSame([], $this->avvisi($turno, $this->ada));
        $polizza = PolizzaVolontari::create(['associazione_id' => $this->associazione->id, 'compagnia' => 'Alfa', 'numero' => '1', 'tipo' => 'collettiva', 'copertura' => 'tutti', 'dal' => '2026-01-01', 'al' => '2026-12-31']);
        $this->assertSame([$this->ada->id => self::FUORI], $this->avvisi($turno, $this->ada));
        $polizza->delete();

        $riga = $this->riga($this->ada);
        $casi = [
            [['cessato_il' => null], null],
            [['cessato_il' => '2026-12-29'], null],
            [['cessato_il' => '2026-12-28'], self::FUORI],
            [['cessato_il' => null, 'iniziato_il' => '2026-12-27'], null],
            [['iniziato_il' => '2026-12-28'], 'Iscritto nel registro dei volontari solo dal giorno del turno'],
            [['iniziato_il' => '2026-12-29'], self::FUORI],
        ];
        foreach ($casi as [$dati, $atteso]) {
            $riga->update($dati);
            $this->assertSame($atteso, $this->avvisi($turno, $this->ada)[$this->ada->id] ?? null, (string) json_encode($dati));
        }

        // Una riga senza scheda vale se il codice fiscale è il suo
        $riga->update(['socio_id' => null, 'codice_fiscale' => self::CF, 'iniziato_il' => '2026-01-10']);
        $this->assertArrayHasKey($this->ada->id, $this->avvisi($turno, $this->ada));
        $this->ada->update(['codice_fiscale' => self::CF]);
        $this->assertSame([], $this->avvisi($turno, $this->ada));
        $this->assertSame([], $this->avvisi($turno));
    }

    public function test_avviso_nella_pagina_del_turno_e_dopo_l_azione(): void
    {
        $bea = $this->volontario('Bea', 'S2');
        $this->riga($bea);
        $turno = $this->turno();
        $this->post(route('turni.assegna', $turno), ['socio_id' => $this->ada->id])->assertSessionHas('success')
            ->assertSessionHas('warning', $this->ada->nome_completo.': non iscritto nel registro dei volontari.');
        $this->get(route('turni.show', $turno))->assertOk()->assertSee(self::FUORI);
        $assegnazione = TurnoAssegnazione::query()->where('socio_id', $this->ada->id)->sole();
        $this->post(route('turni.conferma', [$turno, $assegnazione]))->assertSessionHas('success')
            ->assertSessionHas('warning', fn (string $a): bool => str_contains($a, 'non iscritto nel registro'));

        $altro = $this->turno('2026-12-29');
        $this->post(route('turni.assegna', $altro), ['socio_id' => $bea->id])->assertSessionHas('success')->assertSessionMissing('warning');
    }

    public function test_un_turno_che_chiede_il_registro_non_si_conferma_da_solo(): void
    {
        Notification::fake();
        $turno = Turno::factory()->autoConferma()->create(['associazione_id' => $this->associazione->id, 'data' => '2026-12-28', 'posti' => 5, 'richiede_registro_volontari' => true]);
        $siOffre = function (Socio $socio) use ($turno): TestResponse {
            $this->app['auth']->forgetGuards();

            return $this->actingAs($socio, 'socio')->post(route('area-soci.volontariato.candidati', $turno))->assertSessionHasNoErrors();
        };
        $stato = fn (Socio $socio): ?string => TurnoAssegnazione::query()->withoutGlobalScopes()->where('turno_id', $turno->id)->where('socio_id', $socio->id)->value('stato');

        // Anche se l'associazione non ha ancora scritto nessuno nel registro
        $siOffre($this->ada)->assertSessionHas('success', 'Candidatura inviata: la segreteria verificherà la copertura assicurativa prima di confermare il turno.');
        $this->assertSame(TurnoAssegnazione::STATO_PROPOSTO, $stato($this->ada));

        // Iscritta il giorno del turno no, dal giorno prima sì
        $bea = $this->volontario('Bea', 'S2');
        $ciro = $this->volontario('Ciro', 'S3');
        $this->riga($bea, ['iniziato_il' => '2026-12-28']);
        $this->riga($ciro, ['iniziato_il' => '2026-12-27']);
        $siOffre($bea);
        $siOffre($ciro)->assertSessionHas('success', 'Candidatura confermata. Grazie!');
        $this->assertSame([TurnoAssegnazione::STATO_PROPOSTO, TurnoAssegnazione::STATO_CONFERMATO], [$stato($bea), $stato($ciro)]);

        // Nell'email il rimando al registro solo a chi può aprirlo
        $senzaRegistro = $this->creaUtenteSenzaPermessi();
        Notification::assertSentTo($this->admin, CandidaturaTurnoNotification::class, function (CandidaturaTurnoNotification $n) use ($senzaRegistro): bool {
            $righe = fn (Utente $u): string => implode(' ', $n->toMail($u)->introLines);

            return $n->verificaCopertura && str_contains($righe($this->admin), route('registro-volontari.index'))
                && str_contains($righe($senzaRegistro), 'copertura assicurativa') && ! str_contains($righe($senzaRegistro), route('registro-volontari.index'));
        });
        Notification::assertSentToTimes($this->admin, CandidaturaTurnoNotification::class, 2);

        // Un avviso accodato prima dell'aggiornamento non ha il dato sulla copertura
        $vecchio = unserialize(str_replace('s:17:"verificaCopertura"', 's:17:"verificaCopertur0"', serialize(new CandidaturaTurnoNotification(TurnoAssegnazione::query()->withoutGlobalScopes()->firstOrFail(), true))));
        $this->assertStringNotContainsString('copertura assicurativa', implode(' ', $vecchio->toMail($this->admin)->introLines));

        // Chi è già coperto, senza conferma automatica, aspetta solo la conferma
        $turno->update(['auto_conferma' => false]);
        $elio = $this->volontario('Elio', 'S5');
        $this->riga($elio, ['iniziato_il' => '2026-12-01']);
        $siOffre($elio)->assertSessionHas('success', 'Candidatura inviata: attendi la conferma.');
        $turno->update(['auto_conferma' => true]);

        // Senza l'opzione tutto resta com'era
        $turno->update(['richiede_registro_volontari' => false]);
        $dora = $this->volontario('Dora', 'S4');
        $siOffre($dora);
        $this->assertSame(TurnoAssegnazione::STATO_CONFERMATO, $stato($dora));
    }

    public function test_dal_pannello_si_conferma_lo_stesso_ma_scegliendolo(): void
    {
        $turno = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => '2026-12-28', 'posti' => 5, 'richiede_registro_volontari' => true]);
        $assegna = fn (Socio $s, array $altro = []) => $this->post(route('turni.assegna', $turno), ['socio_id' => $s->id] + $altro);
        // Proporre non è confermare
        $assegna($this->ada)->assertSessionHas('success')->assertSessionMissing('copertura');
        $proposta = TurnoAssegnazione::query()->where('socio_id', $this->ada->id)->sole();
        $conferma = fn (array $dati = []) => $this->post(route('turni.conferma', [$turno, $proposta]), $dati);

        $conferma()->assertRedirect(route('turni.show', $turno))->assertSessionHas('copertura.nome', $this->ada->nome_completo)->assertSessionMissing('success');
        $this->assertFalse($proposta->fresh()->isConfermata());
        $this->get(route('turni.show', $turno))->assertOk()->assertSee('Conferma lo stesso')->assertSee('action="'.route('turni.conferma', [$turno, $proposta]).'"', false);
        $conferma(['copertura_verificata' => 1])->assertSessionHas('success');
        $this->assertTrue($proposta->fresh()->isConfermata());
        $annotate = fn (): int => Activity::query()->where('description', 'Confermato con la copertura assicurativa da verificare')->count();
        $this->assertSame(1, $annotate());

        // Assegnare già confermato chiede la stessa cosa
        $bea = $this->volontario('Bea', 'S2');
        $assegna($bea, ['conferma' => 1])->assertSessionHas('copertura.campi', ['socio_id' => $bea->id, 'conferma' => 1]);
        $this->assertSame(0, TurnoAssegnazione::query()->where('socio_id', $bea->id)->count());
        $assegna($bea, ['conferma' => 1, 'copertura_verificata' => 1])->assertSessionHas('success');
        $this->assertSame(2, $annotate());

        // Chi è iscritto passa subito, e non resta nessuna nota
        $ciro = $this->volontario('Ciro', 'S3');
        $this->riga($ciro);
        $assegna($ciro, ['conferma' => 1])->assertSessionHas('success')->assertSessionMissing('copertura');
        $this->assertSame(2, $annotate());
    }

    public function test_la_scelta_di_partenza_dei_turni_nuovi(): void
    {
        $spunta = fn (string $url): bool => preg_match('/id="richiede_registro_volontari"[^>]*\schecked/', (string) $this->get($url)->assertOk()->getContent()) === 1;
        $this->assertFalse($spunta(route('turni.create')));
        $this->post(route('configurazioni.volontariato'), ['copertura_turni' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($spunta(route('turni.create')));

        $dati = ['titolo' => 'Argine', 'data' => '2026-12-28', 'ora_inizio' => '09:00', 'ora_fine' => '12:00', 'posti' => 2];
        $this->post(route('turni.store'), $dati + ['richiede_registro_volontari' => '1'])->assertSessionHasNoErrors();
        $turno = Turno::query()->where('titolo', 'Argine')->sole();
        $this->assertTrue($turno->richiede_registro_volontari);
        $this->get(route('turni.show', $turno))->assertSee('Solo chi è nel registro dei volontari');
        // In un turno già scritto conta la sua scelta, non quella di partenza
        $this->put(route('turni.update', $turno), $dati + ['richiede_registro_volontari' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse($turno->fresh()->richiede_registro_volontari);
        $this->assertFalse($spunta(route('turni.edit', $turno)));
    }

    public function test_il_registro_lo_legge_solo_chi_puo(): void
    {
        $this->riga($this->volontario('Bea', 'S2'));
        $turno = $this->turno();
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $limitato->syncRoles(['segretario']);
        $limitato->assegnaSedi([$sede->id]);
        foreach ([$this->creaUtenteSenzaPermessi(), $limitato->fresh()] as $utente) {
            $this->come($utente);
            $this->assertSame([], $this->avvisi($turno, $this->ada));
        }
    }

    public function test_riquadro_dei_soci_volontari_da_iscrivere(): void
    {
        $this->riga($this->volontario('Bea', 'S2'));
        $this->volontario('Ciro', 'S3', ['stato' => Socio::STATO_RADIATO]);
        $this->volontario('Dora', 'S4', ['volontario_attivo' => false]);
        $this->riga($this->volontario('Elio', 'S5'), ['cessato_il' => '2026-12-01']);
        $senza = $this->riga(null, ['codice_fiscale' => self::CF]);
        $fede = $this->volontario('Fede', 'S6', ['codice_fiscale' => self::CF]);

        $elenco = app(RegistroVolontari::class)->daIscrivere();
        $this->assertSame([['Ada', null], ['Elio', null], ['Fede', $senza->id]], $elenco->map(fn (array $r): array => [$r['socio']->nome, $r['riga']?->id])->all());

        $this->get(route('registro-volontari.index'))->assertOk()->assertSee('3 soci volontari non sono')
            ->assertSee(route('registro-volontari.index', ['numero_socio' => 'S1']).'#iscrivi', false)
            ->assertSee(route('registro-volontari.edit', [$senza, 'numero_socio' => 'S6']), false);
        $this->get(route('registro-volontari.index', ['numero_socio' => 'S1']))->assertSee('name="numero_socio" value="S1"', false);
        $this->get(route('registro-volontari.edit', [$senza, 'numero_socio' => 'S6']))->assertOk()->assertSee('name="numero_socio" value="S6"', false);

        // Una seconda riga per la stessa persona conterebbe due volte
        $nuova = ['sezione' => 'stabile', 'numero_socio' => 'S6', 'residenza' => 'Modena', 'iniziato_il' => '2026-12-22'];
        $this->post(route('registro-volontari.store'), $nuova)->assertSessionHasErrors(['numero_socio' => "Nel registro c'è già il n. {$senza->numero} con questo codice fiscale: aprilo e scrivi il numero del socio."]);
        $senza->update(['socio_id' => $fede->id]);
        $this->riga($this->ada);
        $this->riga(Socio::query()->where('numero_socio', 'S5')->sole());
        $this->get(route('registro-volontari.index'))->assertDontSee('nel registro</summary>', false);
    }

    public function test_righe_attive_di_chi_non_e_piu_socio(): void
    {
        $resta = $this->riga($this->ada);
        $uscito = $this->riga($this->volontario('Bea', 'S2', ['stato' => Socio::STATO_RADIATO]));
        $cestinato = $this->volontario('Ciro', 'S3');
        $nelCestino = $this->riga($cestinato);
        $cestinato->delete();
        $this->riga($this->volontario('Dora', 'S4', ['stato' => Socio::STATO_DECEDUTO]), ['cessato_il' => '2027-01-31']);
        $this->riga(null);

        $this->assertSame([$uscito->id, $nelCestino->id], app(RegistroVolontari::class)->daVerificare()->pluck('id')->all());
        $this->get(route('registro-volontari.index'))->assertOk()->assertSee('Da verificare')->assertSee(route('registro-volontari.edit', $uscito), false);
        $uscito->update(['cessato_il' => '2026-12-20']);
        $nelCestino->update(['cessato_il' => '2026-12-20']);
        $this->get(route('registro-volontari.index'))->assertDontSee('Da verificare');
        $this->assertNull($resta->fresh()->cessato_il);
    }

    public function test_da_verificare_anche_le_righe_senza_scheda(): void
    {
        $verificare = fn (): array => app(RegistroVolontari::class)->daVerificare()->pluck('id')->all();
        $riga = $this->riga(null, ['codice_fiscale' => self::CF]);
        $this->riga(null, ['codice_fiscale' => 'VRDLGU80A01H501X']);
        $this->assertSame([], $verificare());

        // Il codice fiscale è di chi è uscito, anche scritto in minuscolo
        $bea = $this->volontario('Bea', 'S2', ['codice_fiscale' => self::CF]);
        $this->assertSame([], $verificare());
        $bea->forceFill(['stato' => Socio::STATO_RADIATO, 'codice_fiscale' => strtolower(self::CF)])->saveQuietly();
        $this->assertSame([$riga->id], $verificare());

        // Una scheda doppia nel cestino non conta se la persona è ancora socia
        $bea->delete();
        $this->assertSame([$riga->id], $verificare());
        $attuale = $this->volontario('Bea', 'S7', ['codice_fiscale' => self::CF]);
        $this->assertSame([], $verificare());

        // Un'omonimia con un'altra associazione non dice niente
        $attuale->forceDelete();
        $bea->forceDelete();
        Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'codice_fiscale' => self::CF, 'stato' => Socio::STATO_RADIATO]);
        $this->assertSame([], $verificare());
    }

    public function test_la_cessazione_chiude_la_riga_solo_se_richiesto(): void
    {
        $cessa = fn (Socio $s, array $altro) => $this->post(route('cessazioni.store'), $altro + ['socio_id' => $s->id, 'tipo' => Cessazione::TIPO_DECESSO, 'data' => '2026-12-20'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $riga = $this->riga($this->ada);
        $this->get(route('cessazioni.index'))->assertOk()->assertSee('data-registro="1"', false)->assertSee('name="chiudi_registro"', false);
        $cessa($this->ada, ['chiudi_registro' => '1'])->assertSessionHas('warning', fn (string $a): bool => str_contains($a, 'comunicalo alla compagnia'));
        $this->assertSame('2026-12-20', $riga->fresh()->cessato_il?->toDateString());

        // Senza la spunta resta aperta, e lo si dice
        $bea = $this->volontario('Bea', 'S2');
        $aperta = $this->riga($bea);
        $cessa($bea, ['tipo' => Cessazione::TIPO_DIMISSIONI, 'chiudi_registro' => '0'])->assertSessionHas('warning', fn (string $a): bool => str_contains($a, 'ancora in attività'));
        $this->assertNull($aperta->fresh()->cessato_il);

        // Chi non è nel registro: niente da dire e niente da scrivere
        $cessa($this->volontario('Ciro', 'S3'), ['chiudi_registro' => '1'])->assertSessionMissing('warning');
        $aperta->update(['cessato_il' => '2026-12-20']);
        $this->get(route('cessazioni.index'))->assertDontSee('name="chiudi_registro"', false);
    }

    public function test_date_della_chiusura(): void
    {
        $chiudi = fn (string $data): int => app(RegistroVolontari::class)->chiudi($this->ada, $data);
        $riga = $this->riga($this->ada, ['iniziato_il' => '2026-12-10']);
        // Mai prima dell'inizio
        $this->assertSame(1, $chiudi('2026-12-01'));
        $this->assertSame('2026-12-10', $riga->fresh()->cessato_il?->toDateString());
        // Una fine già scritta e più vicina resta, una più lontana si anticipa
        $riga->update(['cessato_il' => '2026-12-24']);
        $chiudi('2026-12-31');
        $this->assertSame('2026-12-24', $riga->fresh()->cessato_il?->toDateString());
        $chiudi('2026-12-23');
        $this->assertSame('2026-12-23', $riga->fresh()->cessato_il?->toDateString());
        // Una già finita non si tocca; una senza scheda ma con il suo codice fiscale sì
        $riga->update(['cessato_il' => '2026-12-15']);
        $this->ada->update(['codice_fiscale' => self::CF]);
        $senza = $this->riga(null, ['codice_fiscale' => self::CF]);
        $altri = $this->riga(null, ['codice_fiscale' => 'VRDLGU80A01H501X']);
        $this->assertSame([$this->ada->id], app(RegistroVolontari::class)->conRigaAperta(Socio::query()->get()));
        $this->assertSame(1, $chiudi('2026-12-20'));
        $this->assertSame(['2026-12-15', '2026-12-20', null], array_map(fn (VolontarioRegistro $r): ?string => $r->fresh()->cessato_il?->toDateString(), [$riga, $senza, $altri]));
    }

    public function test_chi_vede_una_sola_sede_non_tocca_il_registro(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
        $this->ada->update(['sede_id' => $sede->id]);
        $riga = $this->riga($this->ada);
        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $limitato->syncRoles(['segretario']);
        $limitato->assegnaSedi([$sede->id]);
        $this->come($limitato->fresh());
        $this->get(route('cessazioni.index'))->assertOk()->assertDontSee('name="chiudi_registro"', false);
        $this->post(route('cessazioni.store'), ['socio_id' => $this->ada->id, 'tipo' => Cessazione::TIPO_DECESSO, 'data' => '2026-12-20', 'chiudi_registro' => '1'])
            ->assertSessionHas('success')->assertSessionMissing('warning');
        $this->assertNull($riga->fresh()->cessato_il);
    }
}

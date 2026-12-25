<?php

namespace Tests\Feature\Comunicazione;

use App\Models\Annuncio;
use App\Models\ComunicazioneProgrammata;
use App\Models\EmailQueue;
use App\Models\Socio;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

/** Inizio e fine di un annuncio sono ore italiane; l'app lavora in UTC. */
class OraAnnunciTest extends ComunicazioneTestCase
{
    /** @return array<string, array{0: string, 1: string}> giorno e ore di differenza da UTC */
    public static function stagioni(): array
    {
        return ['ora solare' => ['2027-02-10', '+01:00'], 'ora legale' => ['2027-07-10', '+02:00']];
    }

    #[DataProvider('stagioni')]
    public function test_esce_e_sparisce_all_ora_italiana_scritta(string $giorno, string $fuso): void
    {
        $this->alle("{$giorno}T00:30:00{$fuso}");
        $this->actingAs($this->admin)->post(route('annunci.store'), $this->dati("{$giorno}T09:00", "{$giorno}T18:00"))->assertSessionHasNoErrors();
        $annuncio = Annuncio::query()->sole();
        $this->assertSame("{$giorno} 09:00:00", $annuncio->getRawOriginal('pubblicato_dal'));

        foreach (['08:59:59' => false, '09:00:00' => true, '18:00:00' => true, '18:00:01' => false] as $ora => $visibile) {
            $this->alle("{$giorno}T{$ora}{$fuso}");
            $this->assertSame($visibile, $annuncio->isPubblicato(), $ora);
            $this->assertSame($visibile, Annuncio::query()->pubblicati()->exists(), $ora);
            $pagina = $this->get($this->urlTenant('novita'))->assertOk();
            $visibile ? $pagina->assertSee('Festa di quartiere') : $pagina->assertDontSee('Festa di quartiere');
        }
    }

    public function test_pubblicato_adesso_si_vede_subito(): void
    {
        $this->travelTo('2027-07-10 10:15:30');
        $this->actingAs($this->admin)->post(route('annunci.store'), $this->dati('2027-07-10T12:15'))->assertSessionHasNoErrors();

        $this->assertTrue(Annuncio::query()->sole()->isPubblicato());
        $this->get($this->urlTenant('novita'))->assertOk()->assertSee('Festa di quartiere');
    }

    public function test_l_elenco_distingue_programmato_e_scaduto(): void
    {
        // In Italia sono le 12:15
        $this->travelTo('2027-07-10 10:15:00');
        $annuncio = Annuncio::factory()->create(['associazione_id' => $this->associazione->id, 'pubblicato_dal' => '2027-07-10 12:30:00']);
        $this->actingAs($this->admin)->get(route('annunci.index'))->assertSee('text-dark">Programmato</span>', false);

        $annuncio->update(['pubblicato_dal' => '2027-07-10 11:00:00', 'pubblicato_al' => '2027-07-10 12:00:00']);
        $this->get(route('annunci.index'))->assertSee('bg-dark">Scaduto</span>', false)->assertDontSee('Programmato</span>', false);
    }

    #[DataProvider('stagioni')]
    public function test_il_feed_rss_porta_l_istante_vero(string $giorno, string $fuso): void
    {
        $this->alle("{$giorno}T09:00:00{$fuso}");
        Annuncio::factory()->create(['associazione_id' => $this->associazione->id, 'pubblicato_dal' => "{$giorno} 09:00:00"]);

        $xml = simplexml_load_string((string) $this->get($this->urlTenant('feed.xml'))->assertOk()->getContent());
        $this->assertSame(now()->getTimestamp(), strtotime((string) $xml->channel->item->pubDate));
        $this->assertSame(now()->getTimestamp(), strtotime((string) $xml->channel->lastBuildDate));
    }

    #[DataProvider('stagioni')]
    public function test_una_newsletter_alla_stessa_ora_contiene_l_annuncio(string $giorno, string $fuso): void
    {
        $this->alle("{$giorno}T00:30:00{$fuso}");
        $this->configuraSmtp();
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => 'Attivo']);
        $annuncio = Annuncio::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Festa di quartiere']);
        $this->actingAs($this->admin)->post(route('newsletter.store'), ['titolo' => 'Novità', 'annunci' => [$annuncio->id], 'invia_dal' => "{$giorno}T09:00"])->assertSessionHasNoErrors();
        $annuncio->update(['pubblicato_dal' => "{$giorno} 09:00:00"]);
        auth()->logout();

        $this->alle("{$giorno}T09:00:00{$fuso}");
        $this->artisan('comunicazioni:invia-programmate')->assertSuccessful();

        $this->assertSame(ComunicazioneProgrammata::STATO_ACCODATA, ComunicazioneProgrammata::allTenants()->sole()->stato);
        $this->assertStringContainsString('Festa di quartiere', EmailQueue::allTenants()->sole()->body_html);
    }

    /** L'orologio resta in UTC, come nell'app: del fuso scritto conta solo l'istante. */
    private function alle(string $istante): void
    {
        $this->travelTo(CarbonImmutable::parse($istante)->utc());
    }

    /** @return array<string, mixed> */
    private function dati(string $dal, string $al = ''): array
    {
        return [
            'titolo' => 'Festa di quartiere', 'tipo' => Annuncio::TIPO_COMUNICAZIONE, 'corpo_html' => '<p>Vi aspettiamo.</p>',
            'pubblicato_dal' => $dal, 'pubblicato_al' => $al, 'in_evidenza' => '0', 'solo_soci' => '0',
        ];
    }
}

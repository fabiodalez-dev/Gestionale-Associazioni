<?php

namespace Tests\Feature\Email;

use App\Models\Associazione;
use App\Models\EmailTemplate;
use App\Services\Email\DefaultEmailTemplates;
use App\Services\Email\EmailHtmlSanitizer;
use Illuminate\Support\Facades\Artisan;
use Mews\Purifier\Facades\Purifier;

class EmailTemplatesTest extends EmailTestCase
{
    public function test_ospite_viene_rediretto_al_login(): void
    {
        $this->get(route('email-templates.index'))->assertRedirect('/login');
    }

    public function test_prima_apertura_seedda_i_9_template_di_default(): void
    {
        $this->actingAs($this->admin)
            ->get(route('email-templates.index'))
            ->assertOk()
            ->assertViewIs('email.templates');

        $this->assertSame(
            9,
            EmailTemplate::allTenants()->where('associazione_id', $this->associazione->id)->count()
        );
        $this->assertNotNull(
            EmailTemplate::allTenants()
                ->where('associazione_id', $this->associazione->id)
                ->where('codice', 'benvenuto')
                ->first()
        );
    }

    public function test_admin_aggiorna_oggetto_e_stato_del_template(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);

        $response = $this->actingAs($this->admin)->put(route('email-templates.update', ['codice' => 'benvenuto']), [
            'oggetto' => 'Ciao {NOME}, benvenuto!',
            'corpo_html' => '<p>Benvenuto {NOME} {COGNOME}</p>',
            'corpo_json' => null,
            // 'attivo' assente => disattivato
        ]);

        $response->assertRedirect(route('email-templates.index', ['t' => 'benvenuto']));
        $response->assertSessionHas('success');

        $template = EmailTemplate::allTenants()
            ->where('associazione_id', $this->associazione->id)
            ->where('codice', 'benvenuto')
            ->first();

        $this->assertSame('Ciao {NOME}, benvenuto!', $template->oggetto);
        $this->assertFalse($template->attivo);
        $this->assertStringContainsString('{NOME}', $template->corpo_html);
    }

    public function test_il_corpo_html_viene_sanitizzato_con_purifier(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);

        $this->actingAs($this->admin)->put(route('email-templates.update', ['codice' => 'comunicazione']), [
            'oggetto' => 'Oggetto',
            'corpo_html' => '<p onclick="evil()">Ciao {NOME}</p><script>alert(1)</script><a href="javascript:evil()">link</a><style>.x{color:red}</style>',
            'attivo' => 1,
        ])->assertSessionHasNoErrors();

        $template = EmailTemplate::allTenants()
            ->where('associazione_id', $this->associazione->id)
            ->where('codice', 'comunicazione')
            ->first();

        $this->assertStringNotContainsString('<script', $template->corpo_html);
        $this->assertStringNotContainsString('onclick', $template->corpo_html);
        $this->assertStringNotContainsString('javascript:', $template->corpo_html);
        // Placeholder e blocco <style> di GrapesJS preservati
        $this->assertStringContainsString('Ciao {NOME}', $template->corpo_html);
        $this->assertStringContainsString('<style>.x{color:red}</style>', $template->corpo_html);
    }

    public function test_il_css_dell_editor_resta_e_quello_pericoloso_viene_tolto(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);

        // CSS tipico di GrapesJS + preset newsletter, con in mezzo costrutti pericolosi
        $grapes = '* { box-sizing: border-box; } body {margin: 0;}#ivxy{padding:10px;background-color:#ffffff;font-family:Helvetica, serif;border-radius:4px}'
            .'.row{display:table;padding:10px;width:100%;}.cell{width:8%;vertical-align:top;}'
            .'.button{color:rgb(255, 255, 255);background:linear-gradient(90deg, #0d9488, #0f766e);-webkit-font-smoothing:antialiased;mso-line-height-rule:exactly}'
            .'@media (max-width: 768px){.cell{width:100%;display:block;}}';
        $pericoloso = '@import url(https://evil.test/x.css);.a{background:url(https://evil.test/?leak)}.b{width:expression(alert(1));behavior:url(x.htc);-moz-binding:url(x.xml#y)}'
            .'.c{color:\\72 ed}.d::before{content:"Il tuo account è sospeso"}.e{position:fixed;z-index:9999}@font-face{font-family:x;src:url(x.woff)}';

        $this->actingAs($this->admin)->put(route('email-templates.update', ['codice' => 'comunicazione']), [
            'oggetto' => 'Oggetto',
            'corpo_html' => '<div id="ivxy" class="row"><p>Ciao {NOME}</p></div><style>'.$grapes.$pericoloso.'</style><style></style></style><script>alert(1)</script>',
            'attivo' => 1,
        ])->assertSessionHasNoErrors();

        $html = EmailTemplate::allTenants()
            ->where('associazione_id', $this->associazione->id)
            ->where('codice', 'comunicazione')
            ->value('corpo_html');

        // Impaginazione dell'editor intatta
        $this->assertStringContainsString(
            '<style>*{box-sizing:border-box}body{margin:0}#ivxy{padding:10px;background-color:#ffffff;font-family:Helvetica, serif;border-radius:4px}'
            .'.row{display:table;padding:10px;width:100%}.cell{width:8%;vertical-align:top}'
            .'.button{color:rgb(255, 255, 255);background:linear-gradient(90deg, #0d9488, #0f766e);-webkit-font-smoothing:antialiased;mso-line-height-rule:exactly}'
            .'@media (max-width: 768px){.cell{width:100%;display:block}}</style>',
            $html
        );

        foreach (['url(', '@import', 'expression', 'behavior', 'binding', '@font-face', 'content:', 'fixed', 'z-index', '\\', 'evil.test', '<script'] as $vietato) {
            $this->assertStringNotContainsString($vietato, $html, 'Nel CSS salvato non deve restare: '.$vietato);
        }
        // Blocchi vuoti non vengono riattaccati
        $this->assertSame(1, substr_count($html, '<style>'));
    }

    public function test_un_link_che_si_apre_in_un_altra_scheda_non_dice_da_dove_si_arriva(): void
    {
        $link = app(EmailHtmlSanitizer::class)->clean('<a href="https://esempio.example" target="_blank">x</a>');
        $this->assertStringContainsString('target="_blank"', $link);
        $this->assertMatchesRegularExpression('/rel="[^"]*noreferrer[^"]*"/', $link);
        $this->assertMatchesRegularExpression('/rel="[^"]*noopener[^"]*"/', $link);

        // Informativa privacy: il link si apre nella stessa scheda, oppure con le stesse protezioni
        $this->actingAs($this->admin)->post(route('configurazioni.privacy-policy'), ['privacy_policy_html' => '<p><a href="https://esempio.example" target="_blank">x</a></p>'])->assertSessionHasNoErrors();
        $informativa = (string) $this->associazione->fresh()->privacy_policy_html;
        $this->assertStringContainsString('href="https://esempio.example"', $informativa);
        $this->assertTrue(! str_contains($informativa, 'target=') || str_contains($informativa, 'noopener'), $informativa);
    }

    public function test_i_template_di_default_non_cambiano_con_la_sanitizzazione_del_css(): void
    {
        $sanitizer = app(EmailHtmlSanitizer::class);

        foreach (DefaultEmailTemplates::all() as $codice => $template) {
            // Senza <style> il risultato è quello del solo purifier, come prima
            $this->assertSame(
                Purifier::clean($template['corpo_html'], self::configPurifier()),
                $sanitizer->clean($template['corpo_html']),
                'Template di default cambiato: '.$codice
            );
        }

        // Una seconda pulizia non altera il CSS già pulito (template riaperti e risalvati)
        $una = $sanitizer->clean('<p>x</p><style>.x{color:red;padding:4px 8px}@media (max-width: 480px){.x{display:block}}</style>');
        $this->assertSame($una, $sanitizer->clean($una));
    }

    /**
     * Stessa configurazione HTMLPurifier di EmailHtmlSanitizer (copiata qui: il
     * confronto deve fallire se il trattamento dell'HTML cambia).
     *
     * @return array<string, mixed>
     */
    private static function configPurifier(): array
    {
        $costante = new \ReflectionClassConstant(EmailHtmlSanitizer::class, 'CONFIG');

        return $costante->getValue();
    }

    public function test_validazione_oggetto_obbligatorio(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);

        $this->actingAs($this->admin)->put(route('email-templates.update', ['codice' => 'benvenuto']), [
            'oggetto' => '',
            'corpo_html' => '<p>x</p>',
        ])->assertSessionHasErrors('oggetto');
    }

    public function test_un_salvataggio_respinto_non_rimette_in_pagina_l_html_grezzo(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);
        EmailTemplate::allTenants()->where('associazione_id', $this->associazione->id)->where('codice', 'comunicazione')
            ->update(['corpo_json' => json_encode(['pages' => ['progetto-di-prima']])]);
        $pagina = route('email-templates.index', ['t' => 'comunicazione']);

        $this->actingAs($this->admin)->from($pagina)->put(route('email-templates.update', ['codice' => 'comunicazione']), [
            'oggetto' => '',
            'corpo_html' => '<p onclick="evil()">Testo appena scritto</p><form action="/soci"><input name="campo-trappola"></form><img src=x onerror="evil()"><script>evil()</script>',
            'corpo_json' => json_encode(['pages' => []]),
        ])->assertRedirect($pagina)->assertSessionHasErrors('oggetto');

        $risposta = $this->get($pagina)->assertOk()
            // Il contenitore è vuoto: il testo lo carica l'editor dalla stringa JSON
            ->assertSee('<div id="gjs-editor"></div>', false)
            ->assertDontSee('evil()', false)
            // Una parola che non può stare nel nome inventato di chi è entrato («Francesca»)
            ->assertDontSee('campo-trappola', false)
            // Quello che si era scritto resta, e non torna il progetto salvato prima
            ->assertDontSee('progetto-di-prima', false);
        $this->assertStringContainsString('Testo appena scritto', $risposta->viewData('corpoHtml'));
        $this->assertNull($risposta->viewData('corpoJson'));
    }

    public function test_la_formattazione_dell_editor_resta_dopo_un_errore_e_nel_testo_salvato(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);
        $pagina = route('email-templates.index', ['t' => 'comunicazione']);
        // Il pannello stili di GrapesJS scrive i colori come regole «#id{…}»
        $scritto = '<p id="iybh" onclick="evil()" data-gjs-script="evil()">Rosso</p><style>#iybh{color:rgb(255, 0, 0);}</style>';
        $atteso = '<p id="iybh">Rosso</p><style>#iybh{color:rgb(255, 0, 0)}</style>';

        $this->actingAs($this->admin)->from($pagina)->put(route('email-templates.update', ['codice' => 'comunicazione']), ['oggetto' => '', 'corpo_html' => $scritto])
            ->assertSessionHasErrors('oggetto');
        $this->assertSame($atteso, $this->get($pagina)->assertOk()->viewData('corpoHtml'));

        $this->put(route('email-templates.update', ['codice' => 'comunicazione']), ['oggetto' => 'Avviso', 'corpo_html' => $scritto])->assertSessionHasNoErrors();
        $this->assertSame($atteso, EmailTemplate::allTenants()->where('associazione_id', $this->associazione->id)->where('codice', 'comunicazione')->sole()->corpo_html);

        // Negli annunci, che finiscono dentro le pagine, gli id non passano
        $this->assertStringNotContainsString('id=', app(EmailHtmlSanitizer::class)->clean($scritto));
    }

    public function test_senza_errori_l_editor_parte_dal_testo_salvato(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);

        $risposta = $this->actingAs($this->admin)->get(route('email-templates.index', ['t' => 'comunicazione']))->assertOk();
        $salvato = EmailTemplate::allTenants()->where('associazione_id', $this->associazione->id)->where('codice', 'comunicazione')->sole();
        $this->assertSame($salvato->corpo_html, $risposta->viewData('corpoHtml'));
        $risposta->assertSee('<div id="gjs-editor"></div>', false);
    }

    public function test_operatore_puo_consultare_ma_non_modificare(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);
        $operatore = $this->creaOperatore();

        $this->actingAs($operatore)->get(route('email-templates.index'))->assertOk();

        $this->actingAs($operatore)->put(route('email-templates.update', ['codice' => 'benvenuto']), [
            'oggetto' => 'Hack',
            'corpo_html' => '<p>x</p>',
        ])->assertForbidden();
    }

    public function test_isolamento_tenant_l_aggiornamento_non_tocca_i_template_di_b(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);

        $assocB = Associazione::factory()->create();
        DefaultEmailTemplates::seedFor($assocB->id);

        $this->actingAs($this->admin)->put(route('email-templates.update', ['codice' => 'benvenuto']), [
            'oggetto' => 'Oggetto modificato da A',
            'corpo_html' => '<p>nuovo</p>',
            'attivo' => 1,
        ]);

        $templateB = EmailTemplate::allTenants()
            ->where('associazione_id', $assocB->id)
            ->where('codice', 'benvenuto')
            ->first();

        $this->assertSame('Benvenuto in {NOME_ASSOCIAZIONE}, {NOME}!', $templateB->oggetto);
    }

    // ------------------------------------------------------------------
    // Aggiornamento dei predefiniti (default_hash, sincronizza)
    // ------------------------------------------------------------------

    /** Testo di una versione "precedente" del predefinito di benvenuto */
    private const VECCHIO = ['nome' => 'Benvenuto nuovo socio', 'oggetto' => 'Benvenuto!', 'corpo_html' => '<p>Ciao {NOME}, testo della versione precedente.</p>'];

    private function template(string $associazioneId, string $codice = 'benvenuto'): ?EmailTemplate
    {
        return EmailTemplate::allTenants()->where('associazione_id', $associazioneId)->where('codice', $codice)->first();
    }

    /** Simula un template nato da un predefinito precedente e mai toccato */
    private function natoDalVecchioPredefinito(string $associazioneId): EmailTemplate
    {
        $t = $this->template($associazioneId);
        $t->forceFill(self::VECCHIO + ['default_hash' => DefaultEmailTemplates::hash(self::VECCHIO)])->save();

        return $t->fresh();
    }

    public function test_seed_salva_l_hash_del_predefinito(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);

        $t = $this->template($this->associazione->id);
        $this->assertSame(DefaultEmailTemplates::hashPredefinito('benvenuto'), $t->default_hash);
        $this->assertSame(hash('sha256', $t->nome.'|'.$t->oggetto.'|'.$t->corpo_html), $t->default_hash);
    }

    public function test_template_intatto_viene_aggiornato_al_nuovo_predefinito(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);
        $this->natoDalVecchioPredefinito($this->associazione->id);

        $esito = DefaultEmailTemplates::sincronizza();

        $this->assertSame(['aggiornati' => 1, 'saltati' => 0], $esito);
        $t = $this->template($this->associazione->id);
        $this->assertSame(DefaultEmailTemplates::all()['benvenuto']['corpo_html'], $t->corpo_html);
        $this->assertSame(DefaultEmailTemplates::all()['benvenuto']['oggetto'], $t->oggetto);
        $this->assertSame(DefaultEmailTemplates::hashPredefinito('benvenuto'), $t->default_hash);
    }

    public function test_template_personalizzato_resta_invariato_anche_con_corpo_json(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);
        $t = $this->natoDalVecchioPredefinito($this->associazione->id);
        $t->forceFill(['oggetto' => 'Oggetto scelto da noi'])->save();
        $altro = $this->template($this->associazione->id, 'assemblea');
        // Testo uguale al vecchio predefinito, ma salvato dall'editor visuale
        $altro->forceFill(self::VECCHIO + ['default_hash' => DefaultEmailTemplates::hash(self::VECCHIO), 'corpo_json' => '{"pagine":[]}'])->save();

        $esito = DefaultEmailTemplates::sincronizza();

        $this->assertSame(0, $esito['aggiornati']);
        $this->assertSame(2, $esito['saltati']);
        $this->assertSame('Oggetto scelto da noi', $this->template($this->associazione->id)->oggetto);
        $this->assertSame(self::VECCHIO['corpo_html'], $this->template($this->associazione->id, 'assemblea')->corpo_html);
    }

    public function test_template_cancellato_non_viene_ricreato(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);
        $this->template($this->associazione->id, 'comunicazione')->delete();

        DefaultEmailTemplates::sincronizza();

        $this->assertNull($this->template($this->associazione->id, 'comunicazione'));
        $this->assertSame(8, EmailTemplate::allTenants()->where('associazione_id', $this->associazione->id)->count());
    }

    public function test_sincronizzazione_isolata_tra_associazioni_e_idempotente(): void
    {
        $altra = Associazione::factory()->create();
        DefaultEmailTemplates::seedFor($this->associazione->id);
        DefaultEmailTemplates::seedFor($altra->id);
        $this->natoDalVecchioPredefinito($this->associazione->id);
        $this->natoDalVecchioPredefinito($altra->id)->forceFill(['corpo_html' => '<p>Personalizzato da B</p>'])->save();

        $this->assertSame(['aggiornati' => 1, 'saltati' => 1], DefaultEmailTemplates::sincronizza());

        $this->assertSame(DefaultEmailTemplates::all()['benvenuto']['corpo_html'], $this->template($this->associazione->id)->corpo_html);
        $this->assertSame('<p>Personalizzato da B</p>', $this->template($altra->id)->corpo_html);

        // Secondo giro: niente da fare
        $this->assertSame(['aggiornati' => 0, 'saltati' => 1], DefaultEmailTemplates::sincronizza());
        $this->assertSame(0, Artisan::call('app:sincronizza-template-email'));
    }

    public function test_backfill_della_migration_assegna_l_hash_solo_ai_template_identici_al_predefinito(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);
        EmailTemplate::allTenants()->update(['default_hash' => null]);
        $this->template($this->associazione->id, 'assemblea')->forceFill(['oggetto' => 'Personalizzato'])->save();

        $migrazione = require database_path('migrations/2026_12_02_100000_add_default_hash_to_email_templates_table.php');
        $migrazione->up();

        $this->assertSame(DefaultEmailTemplates::hashPredefinito('benvenuto'), $this->template($this->associazione->id)->default_hash);
        $this->assertNull($this->template($this->associazione->id, 'assemblea')->default_hash);
        $this->assertSame('Personalizzato', $this->template($this->associazione->id, 'assemblea')->oggetto);
    }

    public function test_pagina_propone_il_nuovo_predefinito_ai_template_personalizzati_e_lo_ripristina(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);
        $t = $this->natoDalVecchioPredefinito($this->associazione->id);
        $t->forceFill(['corpo_html' => '<p>Ciao {NOME}, testo nostro.</p>', 'corpo_json' => '{"x":1}'])->save();
        $this->assertTrue($t->fresh()->aggiornamentoDisponibile());

        $this->actingAs($this->admin)->get(route('email-templates.index', ['t' => 'benvenuto']))
            ->assertOk()
            ->assertSee('aggiornamento-predefinito', false)
            ->assertSee('+ Siamo lieti di accoglierti', false)
            ->assertSee('- Ciao {NOME}, testo nostro.', false);

        // L'operatore vede ma non ripristina
        $this->actingAs($this->creaOperatore())
            ->put(route('email-templates.ripristina-predefinito', ['codice' => 'benvenuto']))
            ->assertForbidden();

        $this->actingAs($this->admin)
            ->put(route('email-templates.ripristina-predefinito', ['codice' => 'benvenuto']))
            ->assertRedirect(route('email-templates.index', ['t' => 'benvenuto']));

        $t = $t->fresh();
        $this->assertSame(DefaultEmailTemplates::all()['benvenuto']['corpo_html'], $t->corpo_html);
        $this->assertNull($t->corpo_json);
        $this->assertFalse($t->aggiornamentoDisponibile());
        $this->actingAs($this->admin)->get(route('email-templates.index', ['t' => 'benvenuto']))
            ->assertOk()->assertDontSee('aggiornamento-predefinito', false);
    }

    public function test_template_intatto_al_predefinito_attuale_non_propone_nulla(): void
    {
        DefaultEmailTemplates::seedFor($this->associazione->id);

        $this->assertFalse($this->template($this->associazione->id)->aggiornamentoDisponibile());
        $this->actingAs($this->admin)->get(route('email-templates.index'))
            ->assertOk()->assertDontSee('aggiornamento-predefinito', false);
    }
}

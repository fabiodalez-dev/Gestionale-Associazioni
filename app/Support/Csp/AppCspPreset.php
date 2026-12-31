<?php

namespace App\Support\Csp;

use App\Support\PaginaIncorporata;
use Spatie\Csp\Directive;
use Spatie\Csp\Keyword;
use Spatie\Csp\Policy;
use Spatie\Csp\Preset;
use Spatie\Csp\Scheme;

/**
 * Policy CSP dell'app.
 *
 * Tutti gli asset (Bootstrap, Chart.js, GrapesJS, html5-qrcode…) sono
 * vendorizzati in public/assets/vendor, comprese le icone dell'editor delle
 * email: nessun sito esterno è ammesso, per nessun tipo di file.
 *
 * script-src: 'self' + nonce della richiesta (ogni <script> inline delle view
 * porta @cspNonce, gli handler on* sono stati sostituiti da attributi data-*
 * gestiti in assets/js/azioni-dichiarative.js). Con CSP_NONCE_ENABLED=false si
 * ricade su 'unsafe-inline' come nelle versioni precedenti.
 *
 * style-src resta con 'unsafe-inline': le view usano molti attributi style=""
 * (e Bootstrap/Chart.js/GrapesJS ne scrivono a runtime), che un nonce non può
 * coprire; il rischio residuo è l'iniezione di CSS, non di codice.
 */
class AppCspPreset implements Preset
{
    public function configure(Policy $policy): void
    {
        $policy
            ->add(Directive::DEFAULT, Keyword::SELF)
            ->add(Directive::BASE, Keyword::SELF)
            ->add(Directive::FORM_ACTION, Keyword::SELF)
            ->add(Directive::FRAME_ANCESTORS, array_filter([Keyword::SELF, PaginaIncorporata::origine(request())]))
            ->add(Directive::OBJECT, Keyword::NONE)
            ->add(Directive::CONNECT, Keyword::SELF)
            ->add(Directive::WORKER, Keyword::SELF)
            ->add(Directive::IMG, [Keyword::SELF, Scheme::DATA])
            ->add(Directive::FONT, [Keyword::SELF, Scheme::DATA])
            ->add(Directive::STYLE, [Keyword::SELF, Keyword::UNSAFE_INLINE])
            ->add(Directive::STYLE_ELEM, [Keyword::SELF, Keyword::UNSAFE_INLINE])
            ->add(Directive::SCRIPT, [Keyword::SELF, CspNonce::sorgenteScript()]);
    }
}

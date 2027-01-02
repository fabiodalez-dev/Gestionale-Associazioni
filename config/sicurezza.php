<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 2FA obbligatoria per il super admin
    |--------------------------------------------------------------------------
    |
    | Con il flag acceso un super admin senza autenticazione a due fattori
    | confermata, dopo il login, raggiunge solo la pagina profilo per
    | attivarla (più conferma password, rotte 2FA e logout). Le rotte API
    | (token Bearer), l'installer e la pagina aggiornamenti durante un
    | aggiornamento in corso non sono toccati.
    |
    | SUPER_ADMIN_2FA_OBBLIGATORIA=false la spegne. Nei test, se la variabile
    | non è impostata, il default è spento (le suite esistenti autenticano
    | super admin senza 2FA); impostata in phpunit.xml o con config() viene
    | rispettata come in produzione.
    |
    */

    'super_admin_2fa_obbligatoria' => (bool) env(
        'SUPER_ADMIN_2FA_OBBLIGATORIA',
        env('APP_ENV') !== 'testing',
    ),

    /*
    |--------------------------------------------------------------------------
    | Solo SSO
    |--------------------------------------------------------------------------
    |
    | Il pannello si apre solo con Google o con il provider OpenID Connect: la
    | password non vale più per nessuno, super admin compresi. Si accende da
    | Impostazioni di sistema, che controlla di non chiudere fuori chi salva.
    | Emergenza, dal server: AUTH_SOLO_SSO=false oppure
    | php artisan admin:recupera-accesso --disattiva-solo-sso
    |
    */

    'solo_sso' => (bool) env('AUTH_SOLO_SSO', false),

    // Con un solo servizio attivo la pagina di accesso va subito al provider
    'solo_sso_diretto' => (bool) env('AUTH_SOLO_SSO_DIRETTO', false),

    /*
    |--------------------------------------------------------------------------
    | Solo HTTPS (HSTS)
    |--------------------------------------------------------------------------
    |
    | Per quanti secondi il browser deve aprire questo indirizzo solo in HTTPS.
    | Vuoto = l'intestazione non si manda. 0 = i browser dimenticano la regola
    | ricevuta prima. Vale per tutto l'host, anche per altre applicazioni sullo
    | stesso dominio, e un certificato scaduto non si può più ignorare: conviene
    | partire da un valore basso. Solo in produzione e in HTTPS.
    |
    */

    'hsts_max_age' => is_numeric(env('HSTS_MAX_AGE')) ? max(0, (int) env('HSTS_MAX_AGE')) : null,

    /*
    |--------------------------------------------------------------------------
    | Log di sicurezza per Fail2ban e CrowdSec
    |--------------------------------------------------------------------------
    |
    | Una riga per ogni accesso fallito, codice sbagliato, chiave API non
    | valida e modulo compilato da un programma, con il solo IP. «file» scrive
    | in storage/logs/sicurezza.log, «syslog» nel registro del server.
    | Formato e filtri pronti: docs/FAIL2BAN.md
    |
    */

    'log' => [
        'attivo' => (bool) env('SECURITY_LOG_ENABLED', false),
        'canale' => env('SECURITY_LOG_CHANNEL', 'file'),
    ],

];

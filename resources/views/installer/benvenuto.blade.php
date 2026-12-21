@extends('installer.layout')

@section('title', 'Completata')
@section('step-label', '3 di 3')

@section('content')
    <div class="text-center py-2">
        <i class="bi bi-check-circle-fill check-ok" style="font-size: 2.5rem;"></i>
        <h2 class="mt-3">Installazione completata</h2>
        <p class="subtitle mb-4">
            L'applicazione è pronta e sei già collegato come super amministratore. L'installer è stato disattivato:
            per ripeterlo elimina <code>storage/app/installed.lock</code>.
        </p>
        @if (! ($storageCollegato ?? true))
            <div class="alert alert-warning text-start mb-3" style="font-size: 0.8125rem;">
                Non sono riuscito a creare il collegamento <code>public/storage</code> (serve per le immagini caricate).
                Crealo con <code>php artisan storage:link</code> oppure chiedi al tuo hosting di abilitare i link simbolici.
            </div>
        @endif
        @if (($riscritture['esito'] ?? null) === \App\Support\Sistema\SondaRiscritture::ROTTA)
            <div class="alert alert-warning text-start mb-3" style="font-size: 0.8125rem;" id="avviso-riscritture">
                <strong>Gli indirizzi del sito non funzionano ancora.</strong> {{ $riscritture['messaggio'] }}
            </div>
        @endif
        @if (($passwordBackup ?? null) !== null)
            <div class="alert alert-info text-start mb-3" style="font-size: 0.8125rem;" id="password-backup">
                <p class="mb-2"><strong>Password dei backup.</strong> Gli archivi di backup (che contengono anche il file <code>.env</code> con le credenziali) vengono cifrati con questa password:</p>
                <pre class="mb-2 p-2 bg-white border rounded user-select-all" style="font-size: 0.875rem; white-space: pre-wrap; word-break: break-all;">{{ $passwordBackup }}</pre>
                <p class="mb-0">Copiala e conservala in un posto sicuro, fuori da questo server: senza non potrai aprire i backup per un ripristino. Non verrà mostrata di nuovo; resta salvata nel <code>.env</code> come <code>BACKUP_ARCHIVE_PASSWORD</code>.</p>
            </div>
        @endif
        @if ($emailDaConfigurare ?? false)
            <div class="alert alert-warning text-start mb-3" style="font-size: 0.8125rem;" id="avviso-email">
                <strong>Le email non partono ancora.</strong> Il server di posta non è configurato: inviti, ricevute e promemoria restano nel log.
                Configuralo da <a href="{{ route('impostazioni-sistema.index', ['sezione' => 'email']) }}">Impostazioni di sistema → Email</a>.
            </div>
        @endif
        <a href="{{ route('dashboard') }}" class="btn btn-primary w-100">
            <i class="bi bi-speedometer2 me-2"></i>Vai alla dashboard
        </a>
        <div class="text-start text-muted mt-3 mb-0" style="font-size: 0.78125rem;">
            <p class="mb-1"><strong>Consigliato: il cron per le attività in background.</strong> Nel pannello del tuo hosting (cPanel → Cron Jobs) aggiungi un'attività <strong>ogni minuto</strong> con questo comando:</p>
            <pre class="mb-2 user-select-all" style="white-space: pre-wrap; font-size: 0.75rem;" data-testid="comando-cron">{{ $comandoCron ?? '' }}</pre>
            <p class="mb-0">Spedisce le email in coda, i promemoria e i backup all'ora giusta. Senza cron, su PHP-FPM o LiteSpeed, l'app funziona lo stesso: queste attività partono quando qualcuno apre il sito, quindi in ritardo, mentre il backup automatico e la stampa in coda di molte tessere restano fermi. Con Apache mod_php o CGI il cron è indispensabile. Se hai un server tuo, usa invece un worker permanente (<code>php artisan queue:work --queue={{ app(\App\Services\Sistema\StatoCron::class)->code() }}</code>) più il cron di <code>schedule:run</code>.</p>
        </div>
    </div>
@endsection

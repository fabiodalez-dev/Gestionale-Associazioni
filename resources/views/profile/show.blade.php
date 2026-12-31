@extends('layouts.app')

@section('title', 'Profilo - '.session('app_name', config('app.name')))

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2">Il mio profilo</h1>
        <p class="text-muted mb-0">{{ $utente->nome_completo }} &middot; {{ $utente->email }} &middot; <span class="badge bg-secondary">{{ $utente->ruolo }}</span></p>
    </div>

    @php
        $statusMessages = [
            'two-factor-authentication-enabled' => 'Autenticazione a due fattori avviata: scansiona il QR code e conferma con un codice.',
            'two-factor-authentication-confirmed' => 'Autenticazione a due fattori attivata e confermata.',
            'two-factor-authentication-disabled' => 'Autenticazione a due fattori disattivata.',
            'recovery-codes-generated' => 'Nuovi codici di recupero generati.',
            'password-updated' => 'Password aggiornata con successo.',
        ];
        $status = session('status');
    @endphp
    @if ($status && isset($statusMessages[$status]))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            {{ $statusMessages[$status] }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Chiudi"></button>
        </div>
    @endif

    @if ($twoFactorObbligatoria ?? false)
        <div class="alert alert-warning d-flex align-items-start" role="alert">
            <i class="bi bi-shield-lock me-2 fs-5"></i>
            <div>{{ \App\Http\Middleware\EnsureSuperAdmin2fa::MESSAGGIO }} Le altre pagine restano bloccate finché non confermi il codice dell'app di autenticazione.</div>
        </div>
    @endif

    @if ($staffBloccato)
        <div class="alert alert-warning d-flex align-items-start" role="alert">
            <i class="bi bi-shield-lock me-2 fs-5"></i>
            <div>{{ $messaggioBlocco }}</div>
        </div>
    @endif

    <div class="row g-4">
        @if ($senzaPassword)
            <div class="col-12 col-lg-6">
                <div class="card h-100">
                    <div class="card-header bg-white"><i class="bi bi-key me-2"></i>Password</div>
                    <div class="card-body">
                        <p class="mb-0">Entri senza password, con il servizio collegato qui sotto. Quando il gestionale deve sapere che sei tu, ti chiede di rifare l'accesso o il codice dell'app di verifica.</p>
                    </div>
                </div>
            </div>
        @elseif (! $staffBloccato)
        {{-- Cambio password --}}
        <div class="col-12 col-lg-6">
            <div class="card h-100">
                <div class="card-header bg-white">
                    <i class="bi bi-key me-2"></i>Cambio password
                </div>
                <div class="card-body">
                    @if ($errors->updatePassword->any())
                        <div class="alert alert-danger">
                            <ul class="mb-0 ps-3">
                                @foreach ($errors->updatePassword->all() as $errore)
                                    <li>{{ $errore }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    <form method="POST" action="{{ route('user-password.update') }}">
                        @csrf
                        @method('PUT')
                        @include('formello.campi', ['form' => new \App\Forms\ImpostaPasswordForm(auth()->user(), [
                            'password_attuale' => 'current_password',
                            'error_bag' => 'updatePassword',
                            'dati_utente' => [auth()->user()->email, auth()->user()->nome, auth()->user()->cognome],
                        ])])
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check-lg me-1"></i>Aggiorna password
                        </button>
                    </form>
                </div>
            </div>
        </div>

        @endif

        {{-- Autenticazione a due fattori --}}
        <div class="col-12 col-lg-6">
            <div class="card h-100">
                <div class="card-header bg-white d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-shield-lock me-2"></i>Autenticazione a due fattori (2FA)</span>
                    @if ($twoFactorEnabled)
                        <span class="badge bg-success">Attiva</span>
                    @elseif ($twoFactorPending)
                        <span class="badge bg-warning text-dark">Da confermare</span>
                    @else
                        <span class="badge bg-secondary">Non attiva</span>
                    @endif
                </div>
                <div class="card-body">
                    @if ($errors->confirmTwoFactorAuthentication?->any())
                        <div class="alert alert-danger">
                            {{ $errors->confirmTwoFactorAuthentication->first() }}
                        </div>
                    @endif

                    @if (! $twoFactorEnabled && ! $twoFactorPending)
                        <p class="text-muted">Aggiungi un livello di sicurezza extra al tuo account: ad ogni accesso ti verrà chiesto un codice temporaneo generato da un'app di autenticazione (Google Authenticator, Aegis, 1Password, ...).</p>
                        <form method="POST" action="{{ route('two-factor.enable') }}">
                            @csrf
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-shield-plus me-1"></i>Attiva 2FA
                            </button>
                        </form>
                    @elseif ($twoFactorPending)
                        <p class="text-muted">Scansiona questo QR code con la tua app di autenticazione e inserisci il codice generato per confermare l'attivazione.</p>
                        <div class="text-center mb-3 p-3 bg-white border rounded">
                            {!! $twoFactorQrCodeSvg !!}
                        </div>
                        <p class="small text-muted">Oppure inserisci manualmente la chiave: <code>{{ $twoFactorSetupKey }}</code></p>
                        <form method="POST" action="{{ route('two-factor.confirm') }}" class="mb-3">
                            @csrf
                            <div class="mb-3">
                                <label for="code" class="form-label">Codice di conferma</label>
                                <input type="text" class="form-control" id="code" name="code" inputmode="numeric" pattern="[0-9]*" maxlength="6" placeholder="123456" required autocomplete="one-time-code">
                            </div>
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-check-lg me-1"></i>Conferma e attiva
                            </button>
                        </form>
                        <form method="POST" action="{{ route('two-factor.disable') }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-outline-secondary btn-sm">Annulla attivazione</button>
                        </form>
                    @else
                        <p class="text-muted">L'autenticazione a due fattori è attiva sul tuo account.</p>

                        <h6 class="mt-3">Codici di recupero</h6>
                        <p class="small text-muted">Conserva questi codici in un luogo sicuro: ti permettono di accedere se perdi il dispositivo di autenticazione. Ogni codice è monouso.</p>
                        @if ($codiciNascosti)
                            <p><a href="{{ route('password.confirm') }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-eye me-1"></i>Conferma chi sei per vederli</a></p>
                        @else
                            <div class="bg-light border rounded p-3 mb-3 font-monospace small">
                                @foreach ($recoveryCodes as $codice)
                                    <div>{{ $codice }}</div>
                                @endforeach
                            </div>
                        @endif
                        <div class="d-flex gap-2 flex-wrap">
                            <form method="POST" action="{{ route('two-factor.regenerate-recovery-codes') }}">
                                @csrf
                                <button type="submit" class="btn btn-outline-primary btn-sm">
                                    <i class="bi bi-arrow-repeat me-1"></i>Rigenera codici di recupero
                                </button>
                            </form>
                            <form method="POST" action="{{ route('two-factor.disable') }}" data-conferma="{{ $twoFactorChiesta ? 'La tua associazione chiede il doppio fattore: se lo disattivi e il tempo è finito, potrai solo riattivarlo. Disattivarlo?' : 'Disattivare l\'autenticazione a due fattori?' }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger btn-sm">
                                    <i class="bi bi-shield-x me-1"></i>Disattiva 2FA
                                </button>
                            </form>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        {{-- Google e SSO: chi è collegato può sempre scollegarsi, anche se è stato spento --}}
        @foreach ($accessiEsterni as $accesso)
            @continue(! $accesso->attivo() && ! $accesso->collegato($utente))
            <div class="col-12 col-lg-6">
                <div class="card h-100">
                    <div class="card-header bg-white d-flex justify-content-between align-items-center">
                        <span><i class="bi {{ $accesso->icona() }} me-2"></i>Accesso con {{ $accesso->nome() }}</span>
                        <span class="badge {{ $accesso->collegato($utente) ? 'bg-success' : 'bg-secondary' }}">{{ $accesso->collegato($utente) ? 'Collegato' : 'Non collegato' }}</span>
                    </div>
                    <div class="card-body">
                        @if ($accesso->collegato($utente))
                            @if (filled($accesso->email($utente)))
                                <p class="text-break">Account collegato: <strong>{{ $accesso->email($utente) }}</strong></p>
                            @endif
                            @if (! $accesso->attivo())
                                <p class="text-muted">Al momento l'accesso con {{ $accesso->nome() }} è spento{{ $senzaPassword ? '' : ': entri con email e password' }}.</p>
                            @elseif (! $accesso->vale($utente))
                                <p class="text-muted">Questo account è di un provider che non si usa più: collega quello nuovo.</p>
                            @endif
                        @endif
                        @php
                            $daCollegare = $accesso->attivo() && ! $accesso->vale($utente);
                            $scollegabile = $accesso->collegato($utente) && ! in_array($accesso->sigla(), $indispensabili, true);
                        @endphp
                        @if (! $daCollegare && ! $scollegabile)
                            @if ($accesso->attivo())
                                <p class="text-muted mb-0">È l'unico servizio con cui entri: per questo non si può scollegare.</p>
                            @endif
                        @elseif ($primaDiCollegare !== null)
                            <p class="text-muted">{{ $primaDiCollegare }}</p>
                            @if ($daRiconfermare !== null)
                                <a href="{{ route($daRiconfermare->sigla().'.conferma') }}" class="btn btn-outline-primary">Conferma con {{ $daRiconfermare->nome() }}</a>
                            @endif
                        @else
                            @if ($daCollegare)
                                @unless ($accesso->collegato($utente))
                                    <p class="text-muted">Collega il tuo account {{ $accesso->nome() }} di lavoro per entrare senza scrivere la password. Email, password e verifica in due passaggi restano come sono.</p>
                                @endunless
                                <a href="{{ route($accesso->sigla().'.collega') }}" class="btn btn-primary">Collega account {{ $accesso->nome() }}</a>
                            @endif
                            @if ($scollegabile)
                                <form method="POST" action="{{ route($accesso->sigla().'.scollega') }}" data-conferma="Scollegare l'account {{ $accesso->nome() }}?{{ $senzaPassword ? '' : ' Per entrare userai email e password.' }}" class="d-inline-block">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-outline-danger">Scollega</button>
                                </form>
                            @endif
                        @endif
                    </div>
                </div>
            </div>
        @endforeach

        {{-- La propria scheda socio: la collega solo chi ha aperti tutti e due gli accessi --}}
        @if ($utente->associazione_id !== null)
            <div class="col-12 col-lg-6" id="area-soci">
                <div class="card h-100">
                    <div class="card-header bg-white d-flex justify-content-between align-items-center">
                        <span><i class="bi bi-person-badge me-2"></i>La mia area soci</span>
                        <span class="badge {{ $socioCollegato ? 'bg-success' : 'bg-secondary' }}">{{ $socioCollegato ? 'Collegata' : 'Non collegata' }}</span>
                    </div>
                    <div class="card-body">
                        @if ($socioCollegato)
                            <p>Scheda collegata: <strong>{{ $socioCollegato->nome_completo }}</strong>. La apri dal menu con il tuo nome, senza un secondo accesso.</p>
                        @elseif ($utente->socio_id !== null)
                            <p class="text-muted">Il collegamento non vale più: la password o l'email della scheda è cambiata, o la scheda non può entrare nell'area soci.</p>
                        @endif
                        @if ($socioDaCollegare === null)
                            @unless ($socioCollegato)
                                <p class="text-muted">Sei anche socio? Entra una volta nell'area soci in questo browser, poi torna qui e collega la tua scheda: dopo basta un clic.</p>
                                <a href="{{ route('area-soci.login') }}" class="btn btn-outline-primary">Entra nell'area soci</a>
                            @endunless
                        @elseif ($primaDiCollegare !== null)
                            <p class="text-muted">{{ $primaDiCollegare }}</p>
                            @if ($daRiconfermare !== null)
                                <a href="{{ route($daRiconfermare->sigla().'.conferma') }}" class="btn btn-outline-primary">Conferma con {{ $daRiconfermare->nome() }}</a>
                            @endif
                        @else
                            <p class="text-muted">In questo browser sei entrato nell'area soci come <strong>{{ $socioDaCollegare->nome_completo }}</strong>. Collega questa scheda solo se è la tua.</p>
                            <form method="POST" action="{{ route('profile.area-soci.collega') }}" class="d-inline-block">
                                @csrf
                                <button type="submit" class="btn btn-primary">Collega la mia scheda socio</button>
                            </form>
                        @endif
                        @if ($utente->socio_id !== null)
                            <form method="POST" action="{{ route('profile.area-soci.scollega') }}" class="d-inline-block">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger">Scollega</button>
                            </form>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        @if ($riepilogoAssociazione)
            <div class="col-12 col-lg-6" id="riepilogo">
                <div class="card h-100">
                    <div class="card-header bg-white"><i class="bi bi-envelope-paper me-2"></i>Riepilogo settimanale</div>
                    <div class="card-body">
                        <p>Un'email alla settimana con i numeri di {{ $riepilogoAssociazione->nome }}: domande di iscrizione, quote, scadenze, eventi, turni, saldi. Contiene solo ciò che puoi vedere nel gestionale, senza nomi di persone. Se non c'è niente da dire non arriva.</p>
                        <form method="POST" action="{{ route('profile.riepilogo') }}" class="row g-2 align-items-end">
                            @csrf @method('PUT')
                            <div class="col-sm-7">
                                <label class="form-label" for="riepilogo_giorno">Quando la vuoi</label>
                                <select class="form-select @error('giorno') is-invalid @enderror" id="riepilogo_giorno" name="giorno">
                                    <option value="">Mai (spento)</option>
                                    @foreach (\App\Models\PreferenzaRiepilogo::GIORNI as $numero => $nome)<option value="{{ $numero }}" @selected((int) old('giorno', $riepilogoGiorno) === $numero)>Ogni {{ mb_strtolower($nome) }}</option>@endforeach
                                </select>
                                @error('giorno')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-sm-5"><button type="submit" class="btn btn-primary">Salva</button></div>
                        </form>
                    </div>
                </div>
            </div>
        @endif

        @unless ($staffBloccato || ($twoFactorObbligatoria ?? false))
            @include('profile._dispositivi')
        @endunless
    </div>
@endsection

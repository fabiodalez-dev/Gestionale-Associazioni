@extends('pubblico.layouts.app')

@section('title', __('Richiesta di iscrizione — ').$associazione->nome)

@section('content')
    <div class="row justify-content-center">
        <div class="col-12 col-md-8 col-lg-6">
            <div class="card shadow-sm text-center" style="border-radius: var(--ds-radius-lg);">
                <div class="card-body p-4 p-md-5">
                    @if ($esito === 'inviata')
                        <i class="bi bi-envelope-check text-primary display-4 d-block mb-3" aria-hidden="true"></i>
                        <h1 class="h4 mb-2">{{ __('Controlla la tua email') }}</h1>
                        {{-- L'indirizzo c'è solo subito dopo l'invio: ricaricando la pagina sparisce --}}
                        @if ($email !== null)
                            <p class="mb-2">{{ __('Ti abbiamo scritto a:') }} <strong class="text-break">{{ $email }}</strong></p>
                        @else
                            <p class="mb-2">{{ __('Ti abbiamo scritto all\'indirizzo indicato nel modulo.') }}</p>
                        @endif
                        <p class="mb-2">{{ __('Apri il link nel messaggio per confermare l\'indirizzo e inviare la richiesta di iscrizione. Il link vale :ore ore.', ['ore' => \App\Services\Iscrizioni\FormIscrizioneService::ORE_VALIDITA_CONFERMA]) }}</p>
                        <p class="text-muted small mb-4">{{ __('Non arriva? Guarda nella posta indesiderata e controlla di aver scritto bene l\'indirizzo. Se sei già socio o hai già inviato una richiesta, contatta l\'associazione.') }}</p>
                    @elseif ($esito === 'gia-presente')
                        <i class="bi bi-info-circle text-primary display-4 d-block mb-3" aria-hidden="true"></i>
                        <h1 class="h4 mb-2">{{ __('Sei già tra i soci o hai già una richiesta in attesa') }}</h1>
                        <p class="text-muted mb-4">{{ __('Non devi fare altro: non abbiamo registrato una seconda richiesta. Per qualsiasi dubbio contatta l\'associazione.') }}</p>
                    @elseif ($esito === 'non-valido')
                        <i class="bi bi-link-45deg text-warning display-4 d-block mb-3" aria-hidden="true"></i>
                        <h1 class="h4 mb-2">{{ __('Questo link non vale più') }}</h1>
                        <p class="text-muted mb-4">{{ __('È scaduto o è già stato usato. Se hai già confermato la richiesta non devi fare altro; altrimenti compila di nuovo il modulo.') }}</p>
                    @else
                        <i class="bi bi-check-circle text-success display-4 d-block mb-3" aria-hidden="true"></i>
                        @if ($esito === 'attiva')
                            <h1 class="h4 mb-2">{{ __('Email confermata: benvenuto/a!') }}</h1>
                            <p class="text-muted mb-4">{{ __('La tua iscrizione a :nome è attiva. Riceverai le comunicazioni via email.', ['nome' => $associazione->nome]) }}</p>
                        @else
                            <h1 class="h4 mb-2">{{ __('Email confermata: la richiesta è arrivata') }}</h1>
                            <p class="text-muted mb-4">{{ __('L\'associazione la valuterà e riceverai una risposta via email.') }}</p>
                        @endif
                    @endif

                    <div class="d-grid gap-2 d-sm-flex justify-content-sm-center">
                        @if ($esito === 'non-valido')
                            <a href="{{ route('pubblico.iscriviti', ['associazione' => $associazione->slug] + ($ritorno !== null ? ['ritorno' => $ritorno] : [])) }}" class="btn btn-primary">{{ __('Torna al modulo') }}</a>
                        @endif
                        @if ($sito !== null)
                            {{-- _top: dal modulo incorporato si torna alla pagina intera --}}
                            <a href="{{ $sito }}" target="_top" rel="noopener" class="btn {{ $esito === 'non-valido' ? 'btn-outline-secondary' : 'btn-primary' }}">
                                <i class="bi bi-arrow-left me-1" aria-hidden="true"></i>{{ __('Torna al sito dell\'associazione') }}
                            </a>
                        @else
                            <a href="{{ route('pubblico.home.show', $associazione->slug) }}" class="btn btn-outline-secondary">
                                <i class="bi bi-house me-1" aria-hidden="true"></i>{{ __('Torna alla home') }}
                            </a>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

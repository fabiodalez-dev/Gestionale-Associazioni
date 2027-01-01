@extends('pubblico.layouts.app')

@section('title', __('Diventa socio — ').$associazione->nome)

@section('content')
    <h1 class="h3 mb-4">{{ __('Diventa socio') }}</h1>

    @include('pubblico.account._nav')

    <div class="card" style="max-width: 640px;">
        <div class="card-body">
            @if ($account->socio_id !== null)
                <div class="text-center py-3">
                    <i class="bi bi-patch-check-fill text-success display-5 d-block mb-2"></i>
                    <p class="fw-semibold mb-1">{{ __('Sei già socio di :nome!', ['nome' => $associazione->nome]) }}</p>
                    <a href="{{ route('pubblico.account.tessera', $associazione->slug) }}" class="btn btn-primary btn-sm mt-2">
                        {{ __('Vai a tessera & quote') }}
                    </a>
                </div>
            @elseif ($richiesta !== null && $richiesta->isInAttesa())
                <div class="text-center py-3">
                    <i class="bi bi-hourglass-split text-info display-5 d-block mb-2"></i>
                    <p class="fw-semibold mb-1">{{ __('Richiesta inviata il :data', ['data' => \App\Support\OraItaliana::di($richiesta->created_at)?->format('d/m/Y')]) }}</p>
                    <p class="text-muted mb-2">
                        {{ __('La tua richiesta di iscrizione è in attesa di approvazione: riceverai una risposta via email.') }}
                    </p>
                    <a href="{{ route('pubblico.iscriviti', $associazione->slug) }}" class="btn btn-outline-secondary btn-sm">
                        {{ __('Vedi lo stato della richiesta') }}
                    </a>
                </div>
            @elseif ($richiesta !== null && $richiesta->isUnita())
                <div class="text-center py-3">
                    <i class="bi bi-person-check text-info display-5 d-block mb-2"></i>
                    <p class="fw-semibold mb-1">{{ __('La tua scheda esiste già') }}</p>
                    <p class="text-muted mb-0">{{ __('L\'associazione ha già la tua scheda: chiedile di collegarla a questo account, senza inviare una nuova richiesta.') }}</p>
                </div>
            @elseif ($richiesta !== null && $richiesta->isRifiutata())
                <div class="text-center py-3">
                    <i class="bi bi-x-circle text-danger display-5 d-block mb-2"></i>
                    <p class="fw-semibold mb-1">{{ __('Richiesta rifiutata') }}</p>
                    @if ($richiesta->motivo_rifiuto)
                        <p class="text-muted mb-2">{{ __('Motivo: :motivo_rifiuto', ['motivo_rifiuto' => $richiesta->motivo_rifiuto]) }}</p>
                    @endif
                    <a href="{{ route('pubblico.iscriviti', $associazione->slug) }}" class="btn btn-primary btn-sm mt-1">
                        <i class="bi bi-arrow-repeat me-1"></i>{{ __('Invia una nuova richiesta') }}
                    </a>
                </div>
            @elseif ($richiesta !== null && $richiesta->isApprovata())
                <div class="text-center py-3">
                    <i class="bi bi-patch-check text-success display-5 d-block mb-2"></i>
                    <p class="fw-semibold mb-1">{{ __('Richiesta approvata!') }}</p>
                    <p class="text-muted mb-0">
                        {{ __('La tua iscrizione è stata approvata: l\'associazione sta completando il collegamento della tua scheda socio.') }}
                    </p>
                </div>
            @elseif ($account->richiesta_socio_at !== null)
                <div class="text-center py-3">
                    <i class="bi bi-hourglass-split text-info display-5 d-block mb-2"></i>
                    <p class="fw-semibold mb-1">{{ __('Richiesta inviata il :data', ['data' => \App\Support\OraItaliana::di($account->richiesta_socio_at)?->format('d/m/Y')]) }}</p>
                    <p class="text-muted mb-0">
                        {{ __('L\'associazione sta valutando la tua richiesta e ti contatterà.') }}
                    </p>
                </div>
            @else
                {{-- Fallback (la GET reindirizza già al form di iscrizione) --}}
                <div class="text-center py-3">
                    <p class="text-muted mb-2">{{ __('Vuoi far parte di :nome?', ['nome' => $associazione->nome]) }}</p>
                    <a href="{{ route('pubblico.iscriviti', $associazione->slug) }}" class="btn btn-primary btn-sm">
                        <i class="bi bi-person-heart me-1"></i>{{ __('Iscriviti') }}
                    </a>
                </div>
            @endif
        </div>
    </div>
@endsection

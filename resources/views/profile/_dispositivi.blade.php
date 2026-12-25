{{-- «Dove sei connesso»: solo la persona vede i propri dispositivi e indirizzi IP --}}
<div class="col-12" id="dispositivi">
    <div class="card">
        <div class="card-header bg-white"><i class="bi bi-laptop me-2"></i>Dove sei connesso</div>
        <div class="card-body">
            <p class="text-muted">I dispositivi da cui puoi entrare senza scrivere la password. Quando entri da uno nuovo ricevi un'email.</p>
            <ul class="list-group mb-3">
                @foreach ($dispositivi as $dispositivo)
                    <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2" data-dispositivo>
                        <div>
                            <div class="fw-medium">{{ $dispositivo->descrizione }}</div>
                            <div class="small text-muted text-break">
                                {{ $dispositivo->id === $sessioneCorrente ? 'Lo stai usando ora' : 'Ultimo uso il '.$dispositivo->ultimo_uso_at->timezone('Europe/Rome')->format('d/m/Y \a\l\l\e H:i') }}
                                @if ($dispositivo->ip) &middot; IP {{ $dispositivo->ip }}@endif
                            </div>
                        </div>
                        @if ($dispositivo->id === $sessioneCorrente)
                            <span class="badge bg-success">Questo dispositivo</span>
                        @else
                            <form method="POST" action="{{ route('profile.dispositivi.chiudi', $dispositivo->id) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger" aria-label="Chiudi l'accesso da {{ $dispositivo->descrizione }}">Chiudi</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
            <div class="d-flex flex-wrap gap-2">
                @if ($dispositivi->count() > 1)
                    <form method="POST" action="{{ route('profile.dispositivi.chiudi-tutti') }}" data-conferma="Chiudere tutti gli altri accessi? Resti connesso solo qui.">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-outline-danger"><i class="bi bi-box-arrow-right me-1"></i>Chiudi tutti gli altri</button>
                    </form>
                @endif
                <a href="{{ route('profile.dati') }}" class="btn btn-outline-secondary"><i class="bi bi-download me-1"></i>Scarica i miei dati</a>
            </div>
            <p class="small text-muted mt-3 mb-0">Chi chiudi esce alla pagina successiva. «Ricordami» smette di valere su tutti i dispositivi, anche su questo. Se non riconosci un dispositivo cambia anche la password.</p>
        </div>
    </div>
</div>

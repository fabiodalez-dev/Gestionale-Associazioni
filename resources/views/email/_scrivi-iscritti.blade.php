{{-- Pulsante «Scrivi agli iscritti»: $tipo (corso, evento, squadra, turno) e $record --}}
@if (\Illuminate\Support\Facades\Gate::allows('send', \App\Models\EmailQueue::class) && \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\EmailQueue::class))
    <a href="{{ route('comunicazioni.index', ['a' => $tipo, 'id' => $record->id]) }}" class="btn btn-outline-secondary"><i class="bi bi-envelope me-1"></i>{{ ['squadra' => 'Scrivi alla squadra', 'turno' => 'Scrivi ai volontari'][$tipo] ?? 'Scrivi agli iscritti' }}</a>
@endif

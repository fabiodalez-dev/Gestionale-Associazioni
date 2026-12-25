{{-- Pulsante «Con modello» degli elenchi. Parametri: $rotta (export dell'elenco) e $parametri (filtri correnti). --}}
@can('viewAny', \App\Models\ModelloEsportazione::class)
    @php
        $modelliUsabili = \App\Models\ModelloEsportazione::query()->visibiliA(auth()->user())->orderBy('nome')->get()
            ->filter(fn ($m) => auth()->user()->can('view', $m));
    @endphp
    <div class="btn-group">
        <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-layout-three-columns me-1"></i>Con modello
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
            @foreach ($modelliUsabili as $modelloUsabile)
                <li><a class="dropdown-item" data-modello-esportazione="{{ $modelloUsabile->id }}"
                       href="{{ route($rotta, array_merge($parametri, ['modello' => $modelloUsabile->id])) }}">{{ $modelloUsabile->nome }} <span class="text-muted small">{{ \App\Models\ModelloEsportazione::FORMATI[$modelloUsabile->formato] }}</span></a></li>
            @endforeach
            @if ($modelliUsabili->isNotEmpty())<li><hr class="dropdown-divider"></li>@endif
            <li><a class="dropdown-item" href="{{ route('modelli-esportazione.index') }}">Gestisci i modelli</a></li>
        </ul>
    </div>
@endcan

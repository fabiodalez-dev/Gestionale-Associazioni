@extends('layouts.app')

@section('title', 'Passaggi in auto')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-car-front me-2"></i>Passaggi in auto</h1>
</div>
@if ($attivi)
    <p class="text-muted">Chi va a un evento o a una gara offre posti in auto agli altri. I telefoni li vedono solo loro.</p>
    @forelse ($voci as ['voce' => $v, 'passaggi' => $passaggi, 'aPiedi' => $aPiedi])
        <div class="card mb-3"><div class="card-body">
            <h2 class="h5 text-break">{{ $v->titolo }}</h2>
            <p class="text-muted">{{ \App\Services\EventiVita\PassaggiAuto::quando($v)->locale('it')->isoFormat('dddd D MMMM, H:mm') }}{{ $v->luogo ? ' · '.$v->luogo : '' }}</p>
            <ul class="mb-2">
                @foreach ($passaggi as $p)
                    <li class="text-break">{{ $nomi->has($p->socio_id) ? $p->guida().' da '.$p->partenza : 'Un\'auto di un\'altra sede' }}: posti occupati {{ $p->occupati->count() }} su {{ $p->posti }}@if ($p->occupati->isNotEmpty()) – {{ $p->occupati->map(fn ($o) => $nomi[$o->socio_id] ?? 'altra sede')->join(', ') }}@endif</li>
                @endforeach
            </ul>
            @php($noti = $aPiedi->map(fn ($id) => $nomi[$id] ?? null)->filter())
            <p class="mb-0 text-break"><strong>Senza passaggio: {{ $aPiedi->count() }}</strong>{{ $noti->isNotEmpty() ? ' – '.$noti->sort()->join(', ') : '' }}</p>
        </div></div>
    @empty
        <p>Nessuno ha ancora offerto un passaggio per i prossimi eventi.</p>
    @endforelse
@else
    <p>I soci che vanno allo stesso evento o alla stessa gara possono offrire e prendere posti in auto. Adesso è spento.</p>
@endif
@if ($puoAccendere)
    <form method="POST" action="{{ route('passaggi.impostazioni') }}">
        @csrf @method('PUT')
        <input type="hidden" name="passaggi" value="{{ $attivi ? 0 : 1 }}">
        <button type="submit" class="btn {{ $attivi ? 'btn-outline-secondary' : 'btn-primary' }}">{{ $attivi ? 'Spegni' : 'Accendi' }}</button>
    </form>
@endif
@endsection

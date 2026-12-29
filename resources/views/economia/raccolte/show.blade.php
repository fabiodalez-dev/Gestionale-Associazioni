@extends('layouts.app')

@section('title', $raccolta->nome)

@php
    $euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.');
    $entrate = (float) $movimenti->where('tipo', 'entrata')->sum('importo');
    $uscite = (float) $movimenti->where('tipo', 'uscita')->sum('importo');
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">{{ $raccolta->nome }}</h1>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('raccolte.index') }}" class="btn btn-outline-secondary">Tutte le raccolte</a>
        <a href="{{ route('raccolte.pdf', $raccolta) }}" class="btn btn-primary">Rendiconto PDF</a>
    </div>
</div>
<p>Entrate {{ $euro($entrate) }}, uscite {{ $euro($uscite) }}, ricavato <strong>{{ $euro($entrate - $uscite) }}</strong>.
    @if (! $raccolta->depositata_il)Da depositare al RUNTS con il bilancio entro il {{ $raccolta->depositoEntro()->format('d/m/Y') }}, se l'esercizio coincide con l'anno solare.@endif</p>

<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Movimenti</h2>
    <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>Data</th><th>Descrizione</th><th class="text-end">Entrata</th><th class="text-end">Uscita</th><th></th></tr></thead>
        <tbody>
            @forelse ($movimenti as $movimento)
                <tr><td>{{ $movimento->data->format('d/m/Y') }}</td><td>{{ $movimento->descrizione }}</td>
                    <td class="text-end text-nowrap">{{ $movimento->tipo === 'entrata' ? $euro($movimento->importo) : '' }}</td><td class="text-end text-nowrap">{{ $movimento->tipo === 'uscita' ? $euro($movimento->importo) : '' }}</td>
                    <td class="text-end">@can('update', $raccolta)<form method="POST" action="{{ route('raccolte.scollega', [$raccolta, $movimento]) }}">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Togli il movimento"><i class="bi bi-x-lg"></i></button></form>@endcan</td></tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-3">Nessun movimento collegato.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    @can('update', $raccolta)
        @if ($candidati->isNotEmpty())
            <details>
                <summary>Collega movimenti di prima nota</summary>
                <form method="POST" action="{{ route('raccolte.collega', $raccolta) }}" class="mt-2">
                    @csrf
                    <div class="overflow-auto border rounded p-2 mb-2" style="max-height: 20rem">
                        @foreach ($candidati as $movimento)
                            <div class="form-check"><input type="checkbox" class="form-check-input" name="movimenti[]" value="{{ $movimento->id }}" id="m-{{ $movimento->id }}"><label class="form-check-label" for="m-{{ $movimento->id }}">{{ $movimento->data->format('d/m/Y') }}, {{ $movimento->tipo }} {{ $euro($movimento->importo) }}, {{ $movimento->descrizione }}</label></div>
                        @endforeach
                    </div>
                    <button type="submit" class="btn btn-primary">Collega</button>
                </form>
            </details>
        @endif
    @endcan
</div></div>

@can('update', $raccolta)
    @include('economia.raccolte._pagina')
    <div class="card mb-4"><div class="card-body"><h2 class="h5">Dati e relazione</h2><form method="POST" action="{{ route('raccolte.update', $raccolta) }}">@method('PUT')@include('economia.raccolte._form')</form></div></div>
@endcan
@include('allegati._elenco', ['tipo' => 'raccolte', 'modello' => $raccolta])
@can('update', $raccolta)<a href="{{ route('allegati.index', ['raccolte', $raccolta]) }}" class="btn btn-sm btn-outline-secondary mt-2">Aggiungi allegati</a>@endcan
@can('delete', $raccolta)
    <form method="POST" action="{{ route('raccolte.destroy', $raccolta) }}" class="mt-4" data-conferma="Eliminare la raccolta? I movimenti restano in prima nota.">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger">Elimina raccolta</button></form>
@endcan
@endsection

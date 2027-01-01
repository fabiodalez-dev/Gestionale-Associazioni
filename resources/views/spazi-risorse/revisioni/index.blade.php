@extends('layouts.app')

@section('title', 'Revisioni inventario - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-clipboard-check me-2"></i>Revisioni inventario</h1>
            <p class="text-muted mb-0">Conta fisica delle attrezzature con fotocamera, lettore USB o file</p>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ route('attrezzature.index') }}" class="btn btn-outline-secondary">
                <i class="bi bi-box-seam me-1"></i>Inventario
            </a>
            @can('create', \App\Models\RevisioneInventario::class)
                <a href="{{ route('revisioni-inventario.create') }}" class="btn btn-primary">
                    <i class="bi bi-plus-lg me-1"></i>Nuova revisione
                </a>
            @endcan
        </div>
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Nome</th>
                        <th>Perimetro</th>
                        <th class="text-center">Attrezzature</th>
                        <th>Stato</th>
                        <th>Aperta</th>
                        <th class="text-end">Azioni</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($revisioni as $r)
                        @php
                            $perimetro = array_filter([
                                $r->sede?->nome ? 'Sede '.$r->sede->nome : null,
                                $r->filtro_categoria ? 'Categoria '.$r->filtro_categoria : null,
                                $r->filtroSpazio?->nome ? 'Spazio '.$r->filtroSpazio->nome : null,
                                $r->filtro_ubicazione ? 'Ubicazione '.$r->filtro_ubicazione : null,
                            ]);
                        @endphp
                        <tr>
                            <td><a href="{{ route('revisioni-inventario.show', $r) }}"><strong>{{ $r->nome }}</strong></a></td>
                            <td>{{ $perimetro !== [] ? implode(' · ', $perimetro) : 'Tutto l\'inventario' }}</td>
                            <td class="text-center">{{ $r->righe_count }}</td>
                            <td>
                                @if ($r->isAperta())
                                    <span class="badge bg-success">Aperta</span>
                                @else
                                    <span class="badge bg-secondary">Chiusa il {{ \App\Support\OraItaliana::di($r->chiusa_at)?->format('d/m/Y') }}</span>
                                @endif
                            </td>
                            <td>{{ \App\Support\OraItaliana::di($r->created_at)?->format('d/m/Y H:i') }}@if ($r->apertaDa) <span class="text-muted small">· {{ $r->apertaDa->nome }} {{ $r->apertaDa->cognome }}</span>@endif</td>
                            <td class="text-end">
                                <a href="{{ route('revisioni-inventario.show', $r) }}" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-{{ $r->isAperta() ? 'upc-scan' : 'eye' }}"></i>
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-4">Nessuna revisione inventariale.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="mt-3">{{ $revisioni->links() }}</div>
@endsection

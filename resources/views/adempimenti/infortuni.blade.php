@extends('layouts.app')

@section('title', 'Infortuni - '.session('app_name', config('app.name')))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2"><i class="bi bi-bandaid me-2"></i>Infortuni {{ $anno }}</h1>
        <p class="text-muted mb-0">Fatti, termine per la denuncia e stato della pratica. I dati sono cifrati e li vede solo chi ha il permesso.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('infortuni.registro', ['anno' => $anno]) }}" class="btn btn-outline-secondary"><i class="bi bi-file-earmark-pdf me-1"></i>Registro {{ $anno }}</a>
        <a href="{{ route('infortuni.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Registra un infortunio</a>
    </div>
</div>

<form method="GET" action="{{ route('infortuni.index') }}" class="row g-2 align-items-end mb-3">
    <div class="col-auto"><label class="form-label" for="anno">Anno</label><input type="number" class="form-control" id="anno" name="anno" min="2000" max="{{ \App\Support\OraItaliana::oggi()->year }}" value="{{ $anno }}"></div>
    <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Mostra</button></div>
</form>

@if ($sinistri->isEmpty())
    <p class="text-muted">Nessun infortunio registrato nel {{ $anno }}.</p>
@else
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th>Quando</th><th>Persona</th><th>Luogo</th><th>Stato</th><th>Denuncia entro</th><th>Allegati</th></tr></thead>
            <tbody>
                @foreach ($sinistri as $s)
                    <tr>
                        <td><a href="{{ route('infortuni.edit', $s) }}">{{ $s->accaduto_il->format('d/m/Y H:i') }}</a></td>
                        <td>{{ $s->dati['persona'] ?? '' }}</td>
                        <td>{{ $s->dati['luogo'] ?? '' }}</td>
                        <td>{{ $s->stato() }}</td>
                        <td>
                            @if ($s->denunciato_il === null && $s->chiuso_il === null)
                                {{ $s->denuncia_entro?->format('d/m/Y') ?? 'Da scrivere' }}
                                @if ($s->denuncia_entro !== null && $s->denuncia_entro->toDateString() < now('Europe/Rome')->toDateString())<span class="badge bg-danger">Passato</span>@endif
                            @else
                                —
                            @endif
                        </td>
                        <td><a href="{{ route('allegati.index', ['sinistri', $s]) }}">{{ $s->media_count }}</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
@endsection

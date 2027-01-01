@extends('layouts.app')

@section('title', 'Abilitazioni di '.$persona->nome_completo.' - '.session('app_name', config('app.name')))

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <a class="small" href="{{ route('abilitazioni.index') }}"><i class="bi bi-arrow-left me-1"></i>Formazione e abilitazioni</a>
    <h1 class="h2">{{ $persona->nome }} {{ $persona->cognome }}</h1>
</div>

@if ($abilitazioni->isEmpty())
    <p class="text-muted">Nessuna abilitazione registrata.</p>
@else
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th>Abilitazione</th><th>Data</th><th>Scadenza</th><th>Ente</th><th>Registrata da</th><th class="text-end">Azioni</th></tr></thead>
            <tbody>
                @foreach ($abilitazioni as $a)
                    <tr>
                        <td>{{ $a->tipo->nome }}</td>
                        <td>{{ $a->conseguita_il->format('d/m/Y') }}</td>
                        <td>{{ $a->scade_il?->format('d/m/Y') ?? 'Nessuna' }} @if ($a->scaduta())<span class="badge bg-danger">Scaduta</span>@endif</td>
                        <td>{{ $a->ente ?? '—' }}</td>
                        <td>{{ $a->registrata_da }}</td>
                        <td class="text-end">
                            @unless ($a->tipo->riservata)
                                <a href="{{ route('allegati.index', ['abilitazioni', $a->id]) }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-paperclip me-1"></i>File ({{ $a->media->count() }})</a>
                            @endunless
                            @can('delete', $a)
                                <form method="POST" action="{{ route('abilitazioni.destroy', $a) }}" class="d-inline" data-conferma="Eliminare «{{ $a->tipo->nome }}» del {{ $a->conseguita_il->format('d/m/Y') }}? Si eliminano anche i file.">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button>
                                </form>
                            @endcan
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

@can('create', \App\Models\Abilitazione::class)
    @if ($tipi->isEmpty())
        <p class="text-muted">Il catalogo è vuoto: prima vanno aggiunte le abilitazioni.</p>
    @else
        <form method="POST" action="{{ $registra }}" class="card">
            @csrf
            <div class="card-body row g-2 align-items-end">
                <h2 class="h5">Registra un'abilitazione o un rinnovo</h2>
                <div class="col-md-4">
                    <label class="form-label" for="tipo_id">Abilitazione</label>
                    <select class="form-select" id="tipo_id" name="tipo_id" required>
                        <option value="">Scegli…</option>
                        @foreach ($tipi as $t)<option value="{{ $t->id }}" @selected(old('tipo_id') === $t->id)>{{ $t->nome }}{{ $t->riservata ? ' (riservata)' : '' }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="conseguita_il">Data</label>
                    <input type="date" class="form-control" id="conseguita_il" name="conseguita_il" value="{{ old('conseguita_il') }}" max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="scade_il">Scadenza</label>
                    <input type="date" class="form-control" id="scade_il" name="scade_il" value="{{ old('scade_il') }}" aria-describedby="scade-aiuto">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="ente">Ente</label>
                    <input type="text" class="form-control" id="ente" name="ente" value="{{ old('ente') }}" maxlength="200">
                </div>
                <div class="col-12 form-text" id="scade-aiuto">Senza scadenza si usa la durata del catalogo. Il file si aggiunge dopo. Per le abilitazioni riservate si tiene solo la data del controllo e chi l'ha registrato, senza ente né file.</div>
                <div class="col-12"><button type="submit" class="btn btn-primary">Registra</button></div>
            </div>
        </form>
    @endif
@endcan
@endsection

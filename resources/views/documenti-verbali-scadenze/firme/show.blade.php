@extends('layouts.app')

@section('title', $richiesta->titolo)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">{{ $richiesta->titolo }}</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('firme.index') }}" class="btn btn-outline-secondary">Tutti</a><a href="{{ route('firme.download', $richiesta) }}" class="btn btn-outline-primary">Documento</a><a href="{{ route('firme.pdf', $richiesta) }}" class="btn btn-primary">Registro delle firme</a></div>
</div>
<p>Entro il {{ $richiesta->scade_il->format('d/m/Y') }}. @if ($richiesta->testo)<span style="white-space: pre-line">{{ $richiesta->testo }}</span>@endif</p>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Socio</th><th>Stato</th><th>Firmatario</th></tr></thead>
    <tbody>
        @forelse ($firme as $f)
            <tr><td>{{ $f->socio?->nome_completo }}</td><td>{{ $f->firmato_il ? 'Firmato il '.$f->firmato_il->timezone('Europe/Rome')->format('d/m/Y H:i') : ($f->rifiutato_il ? 'Rifiutato il '.$f->rifiutato_il->timezone('Europe/Rome')->format('d/m/Y') : ($richiesta->scaduta() ? 'Non firmato' : 'In attesa')) }}</td><td>{{ $f->firmatario }}@if ($f->in_qualita_di === 'tutore') (genitore o tutore)@endif</td></tr>
        @empty
            <tr><td colspan="3" class="text-center text-muted py-4">Nessun destinatario.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $firme->links() }}
@if (! $richiesta->scaduta())@can('update', $richiesta)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Aggiungi destinatari</h2>
    <form method="POST" action="{{ route('firme.invita', $richiesta) }}">
        @csrf
        <div class="row g-2">
            @include('soci._destinatari')
            <div class="col-12"><button type="submit" class="btn btn-primary">Invia</button></div>
        </div>
    </form>
</div></div>
@endcan @endif
@can('delete', $richiesta)<form method="POST" action="{{ route('firme.destroy', $richiesta) }}" class="d-inline" data-conferma="Eliminare la richiesta?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>@endcan
@endsection

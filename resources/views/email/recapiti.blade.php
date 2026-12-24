@extends('layouts.app')

@section('title', 'Email non recapitate — '.session('associazione_nome'))

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-envelope-x me-2"></i>Email non recapitate</h1>
    <p class="text-muted mb-0">Gli indirizzi che non funzionano restano fuori dagli invii a più soci. Quando correggi l'email nella scheda, l'indirizzo torna attivo.</p>
</div>

@if ($soci->isEmpty())
    <p class="text-muted">Nessun indirizzo da sistemare.</p>
@else
    <div class="table-responsive mb-2"><table class="table align-middle">
        <thead><tr><th>Socio</th><th>Email</th><th>Problema</th><th><span class="visually-hidden">Azioni</span></th></tr></thead>
        <tbody>
            @foreach ($soci as $socio)
                <tr>
                    <td><a href="{{ route('soci.show', $socio) }}">{{ $socio->cognome }} {{ $socio->nome }}</a></td>
                    <td class="text-break">{{ $socio->email }}</td>
                    <td>
                        @if ($socio->emailNonFunziona())<span class="badge bg-danger">Non funziona</span>@else<span class="badge bg-secondary">{{ $socio->email_errori }} di {{ \App\Models\Socio::EMAIL_ERRORI_MASSIMI }}</span>@endif
                        <div class="small text-muted">{{ $socio->email_errore }}, {{ $socio->email_errore_il?->timezone('Europe/Rome')->format('d/m/Y') }}</div>
                    </td>
                    <td class="text-end">
                        @can('update', $socio)
                            <a href="{{ route('soci.edit', $socio) }}" class="btn btn-sm btn-outline-primary">Correggi</a>
                            <form method="POST" action="{{ route('email-recapiti.destroy', $socio) }}" class="d-inline">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-secondary">Funziona</button></form>
                        @endcan
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table></div>
    {{ $soci->links() }}
    @can('viewAny', \App\Models\Lettera::class)<p>A chi non riceve email puoi scrivere su carta da <a href="{{ route('lettere.index') }}">Lettere ed etichette</a>.</p>@endcan
@endif

<form method="POST" action="{{ route('email-recapiti.store') }}" enctype="multipart/form-data" class="card mb-4">
    @csrf
    <div class="card-body row g-2">
        <h2 class="h5">Segna un indirizzo che non funziona</h2>
        <p class="small text-muted mb-1">Se la casella dell'associazione ha ricevuto un messaggio «non recapitato», caricalo o incolla il testo: il gestionale trova l'indirizzo. Gli errori che il server di posta dà subito vengono già segnati da soli.</p>
        <div class="col-md-6"><label class="form-label" for="file">File del messaggio (.eml o .txt)</label><input type="file" class="form-control" id="file" name="file" accept=".eml,.txt"></div>
        <div class="col-md-6"><label class="form-label" for="indirizzo">Oppure l'indirizzo</label><input type="email" class="form-control" id="indirizzo" name="indirizzo" value="{{ old('indirizzo') }}" maxlength="255"></div>
        <div class="col-12"><label class="form-label" for="messaggio">Testo del messaggio di errore</label><textarea class="form-control" id="messaggio" name="messaggio" rows="4" maxlength="200000">{{ old('messaggio') }}</textarea></div>
        <div class="col-12"><button type="submit" class="btn btn-primary">Segna</button></div>
    </div>
</form>
@endsection

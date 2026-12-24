@extends('layouts.app')

@section('title', 'Conservazione dei dati')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Conservazione dei dati</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('privacy-registri.index') }}" class="btn btn-outline-secondary">Torna ai registri</a></div>
</div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Tempi</h2>
    <p class="text-muted">I dati si tengono solo per il tempo che serve (<a href="https://eur-lex.europa.eu/legal-content/IT/TXT/HTML/?uri=CELEX:32016R0679" target="_blank" rel="noopener">art. 5 GDPR</a>). I mesi li scegli tu, meglio con chi ti segue per la privacy, e vanno scritti anche nell'informativa. Una casella vuota vuol dire che quei dati non si toccano. Nulla si cancella senza la tua conferma.</p>
    <form method="POST" action="{{ route('privacy-registri.conservazione.regole') }}">
        @csrf
        @foreach (\App\Models\RegolaConservazione::CATEGORIE as $codice => $voce)
            <div class="row g-2 mb-3">
                <div class="col-md-8"><strong>{{ $voce['nome'] }}</strong><div class="small text-muted" id="aiuto-{{ $codice }}">{{ $voce['cosa'] }}</div></div>
                <div class="col-md-4"><label class="form-label" for="mesi-{{ $codice }}">Mesi {{ $voce['da'] }}</label><input type="number" class="form-control" id="mesi-{{ $codice }}" name="mesi[{{ $codice }}]" value="{{ old('mesi.'.$codice, $regole[$codice] ?? '') }}" min="{{ \App\Models\RegolaConservazione::MESI_MINIMI }}" max="{{ \App\Models\RegolaConservazione::MESI_MASSIMI }}" aria-describedby="aiuto-{{ $codice }}" @cannot('create', \App\Models\RegolaConservazione::class) disabled @endcannot></div>
            </div>
        @endforeach
        @can('create', \App\Models\RegolaConservazione::class)
            <button type="submit" class="btn btn-primary">Salva i tempi</button>
        @endcan
    </form>
    @if ($senzaData > 0 && isset($regole['soci_cessati']))
        <div class="alert alert-info mt-3 mb-0">{{ $senzaData === 1 ? 'Un socio cessato non ha' : $senzaData.' soci cessati non hanno' }} la data di cessazione e resta fuori dal conteggio: registrala in <a href="{{ route('cessazioni.index') }}">Cessazioni</a>.</div>
    @endif
</div></div>
@can('applica', \App\Models\RegolaConservazione::class)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Dati oltre il tempo scelto</h2>
    @if (array_sum(array_column($anteprima, 'totale')) === 0)
        <p class="mb-0">{{ $regole === [] ? 'Scegli prima i tempi.' : 'Nessuno, per ora.' }} Ogni mese il gestionale ricontrolla e, se serve, crea un'attività.</p>
    @else
        <p class="text-muted">Tra i soci cessati restano fuori quelli con una richiesta sui dati ancora aperta o una limitazione in corso, gli istruttori attivi e chi fa ancora il volontario. Per domande e account controlla tu che non ci siano richieste in sospeso. Quote, ricevute e movimenti non cambiano.</p>
        @foreach ($anteprima as $codice => $voce)
            @continue($voce['totale'] === 0)
            <h3 class="h6">{{ \App\Models\RegolaConservazione::CATEGORIE[$codice]['nome'] }}: {{ $voce['totale'] }}</h3>
            <ul>
                @foreach ($voce['righe'] as $riga)
                    <li>{{ $riga['nome'] }}, {{ $riga['dettaglio'] }}</li>
                @endforeach
            </ul>
            @if ($voce['totale'] > count($voce['righe']))
                <p class="small text-muted">Questi sono i primi {{ count($voce['righe']) }}: dopo la conferma vedrai gli altri.</p>
            @endif
        @endforeach
        <form method="POST" action="{{ route('privacy-registri.conservazione.applica') }}" data-conferma="Cancellare per sempre questi dati?">
            @csrf
            <input type="hidden" name="impronta" value="{{ $impronta }}">
            <div class="form-check mb-3"><input type="checkbox" class="form-check-input" id="conferma" name="conferma" value="1" required><label class="form-check-label" for="conferma">Ho controllato l'elenco e fatto un backup. So che i dati cancellati non si recuperano.</label></div>
            <button type="submit" class="btn btn-danger">Riduci questi dati</button>
        </form>
    @endif
</div></div>
@endcan
@endsection

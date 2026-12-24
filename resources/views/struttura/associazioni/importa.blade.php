@extends('layouts.app')

@section('title', 'Importa un\'associazione')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Importa un'associazione</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('associazioni.index') }}" class="btn btn-outline-secondary">Torna alle associazioni</a></div>
</div>
<div class="card mb-4"><div class="card-body">
    <p>Riporta qui un'associazione da un archivio creato con «Esporta tutti i dati» in un'altra installazione della stessa versione.</p>
    <p class="text-muted">Importa solo archivi di cui conosci la provenienza e fai prima un backup. Password, codici di verifica e chiavi dei servizi esterni non ci sono: ognuno sceglie una password nuova da «Password dimenticata», pagamenti e posta si configurano di nuovo.</p>
    @if ($stato !== null)
        @if ($stato['fase'] === 'fatta')
            <div class="alert alert-success">{{ $stato['nome'] ?? 'L\'associazione' }} è stata importata: {{ $stato['righe'] ?? 0 }} righe e {{ $stato['file'] ?? 0 }} file.</div>
            @if (($stato['saltati'] ?? 0) + ($stato['scollegati'] ?? 0) > 0)
                <p>File scartati: {{ $stato['saltati'] ?? 0 }}. Collegamenti a dati che non erano nell'archivio, tolti: {{ $stato['scollegati'] ?? 0 }}.</p>
            @endif
        @elseif ($stato['fase'] === 'errore')
            <div class="alert alert-danger">Importazione non riuscita: {{ $stato['errore'] ?? '' }}</div>
            <p>{{ isset($stato['fatti']) ? 'I dati ci sono già, mancano dei file: riprova per continuare.' : 'Nessun dato è stato scritto.' }}</p>
        @else
            <div class="alert alert-info">Importazione di {{ $stato['nome'] ?? 'un\'associazione' }} in corso. Va avanti con il cron: ricarica la pagina tra qualche minuto.</div>
        @endif
    @elseif ($esame !== null)
        @if ($esame['nome'] !== '')
            <p>Nell'archivio c'è <strong>{{ $esame['nome'] }}</strong>, {{ array_sum($esame['manifesto']['righe'] ?? []) }} righe, creato il {{ \Illuminate\Support\Carbon::parse($esame['manifesto']['creato_il'] ?? 'now')->timezone('Europe/Rome')->format('d/m/Y H:i') }}.</p>
        @endif
        @if (($esame['manifesto']['omesse'] ?? []) !== [])
            <div class="alert alert-warning">L'archivio non è completo: chi l'ha creato non poteva leggere {{ implode(', ', array_filter((array) $esame['manifesto']['omesse'], 'is_string')) }}. Quei dati non saranno importati.</div>
        @endif
        @foreach ($esame['problemi'] as $problema)
            <div class="alert alert-danger">{{ $problema }}</div>
        @endforeach
    @endif

    @if (($esame !== null && $esame['problemi'] === []) || ($stato['fase'] ?? '') === 'errore')
        <form method="POST" action="{{ route('associazioni.importa.avvia') }}" class="mb-3">
            @csrf
            @include('struttura.esportazione._conferma', ['id' => 'importa'])
            <button type="submit" class="btn btn-primary mt-3">{{ $stato === null ? 'Importa' : 'Riprova' }}</button>
        </form>
    @endif
    @if ($stato === null)
        <form method="POST" action="{{ route('associazioni.importa.carica') }}" enctype="multipart/form-data">
            @csrf
            <label class="form-label" for="parti">Archivio (tutte le parti)</label>
            <input type="file" class="form-control" id="parti" name="parti[]" accept=".zip" multiple required>
            <div class="form-text">Se è troppo grande per il caricamento dal sito, copia gli ZIP nella cartella <code>storage/app/private/{{ \App\Services\Esportazione\ImportaAssociazione::CARTELLA }}</code> e ricarica la pagina.</div>
            <button type="submit" class="btn btn-outline-primary mt-2">Carica</button>
        </form>
    @endif
    @if ($esame !== null || in_array($stato['fase'] ?? '', ['fatta', 'errore'], true))
        <form method="POST" action="{{ route('associazioni.importa.annulla') }}" class="mt-3" data-conferma="Togliere gli archivi caricati?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-secondary">{{ ($stato['fase'] ?? '') === 'fatta' ? 'Chiudi' : 'Togli gli archivi caricati' }}</button></form>
    @endif
</div></div>
@endsection

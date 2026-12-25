@extends('layouts.app')

@section('title', $azione->nome)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0"><i class="bi {{ $azione->icona }} me-2"></i>{{ $azione->nome }}</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('azioni-esterne.index') }}" class="btn btn-outline-secondary">Tutte le azioni</a></div>
</div>
@if (session('segreto'))
    <div class="alert alert-warning"><p class="mb-1">Copia ora il segreto con cui verificare la firma: non lo mostreremo più.</p><code class="user-select-all text-break">{{ session('segreto') }}</code></div>
@endif
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Impostazioni</h2>
    <form method="POST" action="{{ route('azioni-esterne.update', $azione) }}">
        @csrf
        @method('PUT')
        <div class="row g-3">
            @include('api-v1._azione-esterna-campi')
            <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="attivo" name="attivo" value="1" @checked($errors->any() ? old('attivo') : $azione->attivo)><label class="form-check-label" for="attivo">Attiva</label></div></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
        </div>
    </form>
    <div class="d-flex flex-wrap gap-2 mt-3">
        <form method="POST" action="{{ route('azioni-esterne.segreto', $azione) }}" data-conferma="Creare un nuovo segreto? Quello attuale smette di valere subito.">@csrf<button type="submit" class="btn btn-sm btn-outline-secondary">Nuovo segreto</button></form>
        <form method="POST" action="{{ route('azioni-esterne.destroy', $azione) }}" data-conferma="Eliminare l'azione? Il registro delle chiamate resta.">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>
    </div>
</div></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Per chi scrive il programma</h2>
    <p>Il gestionale manda una richiesta POST in JSON, firmata come i webhook: <code>X-Webhook-Firma</code> contiene <code>t</code> (secondi) e <code>v1</code>, l'HMAC-SHA256 di <code>t.corpo</code> calcolato con il segreto. Rifiuta le firme sbagliate o più vecchie di 5 minuti.</p>
    <p>Il corpo porta <code>operatore</code>, <code>soci</code> (solo identificativi) e <code>gettone</code>. Prima di fare il lavoro verifica il gettone, che vale una volta sola e per pochi minuti: <code>POST {{ url('/api/v1/azioni-esterne/verifica') }}</code> con <code>gettone</code> e <code>azione_id</code> (<code class="user-select-all text-break">{{ $azione->id }}</code>) e una chiave API dell'associazione.</p>
    <p class="mb-0">Rispondi entro 10 secondi con un codice 2xx. Se vuoi, nel JSON di risposta metti <code>messaggio</code>, un testo da mostrare all'operatore, e <code>apri</code>, un indirizzo https che l'operatore può aprire. La guida completa è in <code>docs/AZIONI-ESTERNE.md</code>.</p>
</div></div>
@endsection

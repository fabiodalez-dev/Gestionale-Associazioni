@extends('layouts.app')

@section('title', $trattamento->nome)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">{{ $trattamento->nome }}</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('privacy-registri.index') }}" class="btn btn-outline-secondary">Torna ai registri</a></div>
</div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Dati del trattamento</h2>
    <form method="POST" action="{{ route('privacy-registri.update', $trattamento) }}">
        @csrf
        @method('PUT')
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="nome">Trattamento *</label><input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome', $trattamento?->nome) }}" required maxlength="150"></div>
            <div class="col-md-6"><label class="form-label" for="base_giuridica">Base giuridica *</label><input type="text" class="form-control" id="base_giuridica" name="base_giuridica" value="{{ old('base_giuridica', $trattamento?->base_giuridica) }}" required maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="finalita">Finalità *</label><textarea class="form-control" id="finalita" name="finalita" rows="3" required>{{ old('finalita', $trattamento?->finalita) }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="dati">Categorie di dati *</label><textarea class="form-control" id="dati" name="dati" rows="3" required>{{ old('dati', $trattamento?->dati) }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="interessati">Interessati *</label><input type="text" class="form-control" id="interessati" name="interessati" value="{{ old('interessati', $trattamento?->interessati) }}" required maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="conservazione">Conservazione *</label><input type="text" class="form-control" id="conservazione" name="conservazione" value="{{ old('conservazione', $trattamento?->conservazione) }}" required maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="destinatari">Destinatari</label><textarea class="form-control" id="destinatari" name="destinatari" rows="3">{{ old('destinatari', $trattamento?->destinatari) }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="misure">Misure di sicurezza</label><textarea class="form-control" id="misure" name="misure" rows="3">{{ old('misure', $trattamento?->misure) }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="trasferimenti">Trasferimenti fuori dallo SEE</label><input type="text" class="form-control" id="trasferimenti" name="trasferimenti" value="{{ old('trasferimenti', $trattamento?->trasferimenti) }}" maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="rivisto_il">Rivisto il</label><input type="date" class="form-control" id="rivisto_il" name="rivisto_il" value="{{ old('rivisto_il', $trattamento?->rivisto_il?->toDateString()) }}"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
        </div>
    </form>
</div></div>
@endsection

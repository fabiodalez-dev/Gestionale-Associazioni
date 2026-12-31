@extends('layouts.app')

@section('title', 'Nuovo rimborso')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">Nuovo rimborso per un volontario</h1>
    <a href="{{ route('rimborsi.index') }}" class="btn btn-outline-secondary">Tutti i rimborsi</a>
</div>
<p class="text-muted">Per chi consegna la richiesta su carta. Valgono gli stessi limiti dell'area soci: senza giustificativo al massimo {{ \App\Models\RimborsoSpese::LIMITE_GIORNO }} € al giorno e {{ \App\Models\RimborsoSpese::LIMITE_MESE }} € al mese, solo per le spese ammesse dal direttivo.</p>
<div class="card"><div class="card-body">
    <form method="POST" action="{{ route('rimborsi.store') }}" enctype="multipart/form-data">
        @csrf
        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <label class="form-label" for="socio_id">Volontario</label>
                <select class="form-select @error('socio_id') is-invalid @enderror" id="socio_id" name="socio_id" required>
                    <option value="">Scegli…</option>
                    @foreach ($soci as $socio)
                        <option value="{{ $socio->id }}" @selected(old('socio_id') === $socio->id)>{{ $socio->cognome }} {{ $socio->nome }}{{ $socio->numero_socio ? ' (n. '.$socio->numero_socio.')' : '' }}</option>
                    @endforeach
                </select>
                @error('socio_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-6"><label class="form-label" for="descrizione">Attività</label><input type="text" class="form-control" id="descrizione" name="descrizione" maxlength="200" required value="{{ old('descrizione') }}" placeholder="Es. trasporto pacchi alimentari, marzo"></div>
        </div>
        @include('economia.rimborsi._voci', ['autocertifica' => 'autocertificata sul modulo firmato'])
        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <label class="form-label" for="modulo">Modulo firmato dal volontario</label>
                <input type="file" class="form-control @error('modulo') is-invalid @enderror" id="modulo" name="modulo" required accept=".pdf,.jpg,.jpeg,.png,.webp" aria-describedby="moduloAiuto">
                @error('modulo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text" id="moduloAiuto">Con la dichiarazione di aver sostenuto le spese (artt. 46 e 76 D.P.R. 445/2000): non la può fare la segreteria al suo posto.</div>
            </div>
            <div class="col-md-6"><label class="form-label" for="file">Giustificativi</label><input type="file" class="form-control" id="file" name="file[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp"></div>
        </div>
        @include('economia.rimborsi._conto', ['conto' => null])
        <button type="submit" class="btn btn-primary">Registra il rimborso</button>
    </form>
</div></div>
@endsection

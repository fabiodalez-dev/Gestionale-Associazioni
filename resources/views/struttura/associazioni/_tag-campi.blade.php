{{-- Nome e associazioni di un tag. Parametri: id (anche nome dell'error bag), nome, scelte --}}
@php
    $errori = $errors->getBag($id);
    $rifiutato = $errori->any();
@endphp
<div class="mb-3">
    <label class="form-label" for="nome-{{ $id }}">Nome</label>
    <input type="text" class="form-control @if ($errori->has('nome')) is-invalid @endif" id="nome-{{ $id }}" name="nome" maxlength="60" required value="{{ $rifiutato ? old('nome') : $nome }}">
    @if ($errori->has('nome'))<div class="invalid-feedback">{{ $errori->first('nome') }}</div>@endif
</div>
<fieldset class="mb-3">
    <legend class="fs-6">Associazioni</legend>
    @if ($errori->has('associazioni*'))<div class="text-danger small">{{ $errori->first('associazioni*') }}</div>@endif
    @include('struttura.associazioni._scelta', ['id' => 'a-'.$id, 'scelte' => $rifiutato ? array_filter((array) old('associazioni'), 'is_string') : $scelte])
</fieldset>

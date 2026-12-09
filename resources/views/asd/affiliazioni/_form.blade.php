<form method="POST" action="{{ $azione }}" class="row g-2 align-items-end">
    @csrf
    @if ($metodo !== 'POST')
        @method($metodo)
    @endif
    <div class="col-md-3">
        <label class="form-label" for="{{ $prefisso }}-tipo">Tipo</label>
        <select class="form-select" id="{{ $prefisso }}-tipo" name="tipo" required>
            @foreach (\App\Models\AffiliazioneSportiva::TIPI as $valore => $etichetta)
                <option value="{{ $valore }}" @selected(($affiliazione?->tipo ?? 'eps') === $valore)>{{ $etichetta }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-3">
        <label class="form-label" for="{{ $prefisso }}-nome">Nome</label>
        <input type="text" class="form-control" id="{{ $prefisso }}-nome" name="nome" maxlength="150" required value="{{ $affiliazione?->nome }}" placeholder="es. Unione Italiana Sport Per tutti">
    </div>
    <div class="col-md-2">
        <label class="form-label" for="{{ $prefisso }}-sigla">Sigla</label>
        <input type="text" class="form-control" id="{{ $prefisso }}-sigla" name="sigla" maxlength="20" value="{{ $affiliazione?->sigla }}" placeholder="es. UISP">
    </div>
    <div class="col-md-2">
        <label class="form-label" for="{{ $prefisso }}-codice">Codice affiliazione</label>
        <input type="text" class="form-control" id="{{ $prefisso }}-codice" name="codice_affiliazione" maxlength="50" value="{{ $affiliazione?->codice_affiliazione }}">
    </div>
    <div class="col-md-2">
        <div class="form-check mb-2">
            <input type="hidden" name="attiva" value="0">
            <input class="form-check-input" type="checkbox" id="{{ $prefisso }}-attiva" name="attiva" value="1" @checked($affiliazione?->attiva ?? true)>
            <label class="form-check-label" for="{{ $prefisso }}-attiva">Attiva</label>
        </div>
        <button type="submit" class="btn btn-primary btn-sm">{{ $etichettaInvio }}</button>
    </div>
</form>

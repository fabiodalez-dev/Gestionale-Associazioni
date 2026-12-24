{{-- Entrata e uscita di oggi. $azione: url del modulo, $ritiro: valore => nome, $dentro: è entrato e non ancora uscito --}}
@if ($errors->any())<div class="alert alert-danger" role="alert">@foreach ($errors->all() as $errore)<div>{{ $errore }}</div>@endforeach</div>@endif
<form method="POST" action="{{ $azione }}">
    @csrf
    @if (! $dentro)
        <button type="submit" name="tipo" value="entrata" class="btn btn-primary">Segna l'entrata</button>
    @else
        <input type="hidden" name="tipo" value="uscita">
        <div class="row g-2 align-items-end">
            <div class="col-sm-5">
                <label class="form-label" for="chi">Chi ritira</label>
                <select class="form-select" id="chi" name="chi" required>
                    <option value="">Scegli…</option>
                    @foreach ($ritiro as $valore => $nome)<option value="{{ $valore }}" @selected(old('chi') === $valore)>{{ $nome }}</option>@endforeach
                </select>
            </div>
            <div class="col-sm-5">
                <label class="form-label" for="nome">Nome, se è un'altra persona</label>
                <input type="text" class="form-control" id="nome" name="nome" maxlength="150" value="{{ old('nome') }}">
            </div>
            <div class="col-sm-2"><button type="submit" class="btn btn-primary w-100">Segna l'uscita</button></div>
        </div>
        <div class="form-text">Se la persona non è in elenco, chiama prima il tutore.</div>
    @endif
</form>

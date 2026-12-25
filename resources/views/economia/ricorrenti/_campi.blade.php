{{-- Campi di un movimento ricorrente: $voce null per uno nuovo --}}
@php($data = $voce?->prossimaUtile())
<div class="row g-3">
    <div class="col-md-6"><label class="form-label" for="descrizione">Descrizione</label><input type="text" class="form-control" id="descrizione" name="descrizione" maxlength="200" required value="{{ old('descrizione', $voce?->descrizione) }}" placeholder="Affitto della sede"></div>
    <div class="col-md-3"><label class="form-label" for="importo">Importo (&euro;)</label><input type="number" step="0.01" min="0.01" class="form-control" id="importo" name="importo" required value="{{ old('importo', $voce?->importo) }}"><div class="form-text">Per le bollette quello solito: si corregge quando registri.</div></div>
    <div class="col-md-3"><label class="form-label" for="categoria_id">Categoria</label>
        <select class="form-select" id="categoria_id" name="categoria_id" required>
            <option value="">Scegli</option>
            @foreach (['uscita' => 'Uscite', 'entrata' => 'Entrate'] as $tipo => $nome)
                <optgroup label="{{ $nome }}">@foreach ($categorie->where('tipo', $tipo) as $categoria)<option value="{{ $categoria->id }}" @selected(old('categoria_id', $voce?->categoria_id) === $categoria->id)>{{ $categoria->nome }}</option>@endforeach</optgroup>
            @endforeach
        </select></div>
    <div class="col-md-3"><label class="form-label" for="ogni_mesi">Ogni quanto</label>
        <select class="form-select" id="ogni_mesi" name="ogni_mesi" required>@foreach (\App\Models\MovimentoRicorrente::CADENZE as $mesi => $nome)<option value="{{ $mesi }}" @selected((int) old('ogni_mesi', $voce->ogni_mesi ?? 1) === $mesi)>{{ $nome }}</option>@endforeach</select></div>
    <div class="col-md-3"><label class="form-label" for="prossima">{{ $voce ? 'Prossima data' : 'Prima data' }}</label><input type="date" class="form-control" id="prossima" name="prossima" required value="{{ old('prossima', $data?->toDateString()) }}">
        <div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="fine_mese" name="fine_mese" value="1" @checked(old('_token') === null ? $voce?->giorno === 31 : old('fine_mese'))><label class="form-check-label" for="fine_mese">L'ultimo giorno del mese</label></div></div>
    <div class="col-md-3"><label class="form-label" for="fino_al">Fino al (facoltativo)</label><input type="date" class="form-control" id="fino_al" name="fino_al" value="{{ old('fino_al', $voce?->fino_al?->toDateString()) }}"></div>
    <div class="col-md-3"><label class="form-label" for="metodo">Metodo</label><input type="text" class="form-control" id="metodo" name="metodo" maxlength="50" value="{{ old('metodo', $voce?->metodo) }}" placeholder="contanti, bonifico, POS, ..."></div>
    @if ($conti->isNotEmpty())
        <div class="col-md-3"><label class="form-label" for="conto_id">Conto</label>
            <select class="form-select" id="conto_id" name="conto_id"><option value="">Secondo il metodo</option>@foreach ($conti as $conto)<option value="{{ $conto->id }}" @selected(old('conto_id', $voce?->conto_id) === $conto->id)>{{ $conto->nome }}{{ $conto->attivo ? '' : ' (chiuso)' }}</option>@endforeach</select></div>
    @endif
    @if ($asdAttiva)
        <div class="col-md-3"><label class="form-label" for="natura">Natura fiscale</label>
            <select class="form-select" id="natura" name="natura"><option value="">Come la categoria</option>@foreach (\App\Settings\AsdFiscoSettings::NATURE as $valore => $nome)<option value="{{ $valore }}" @selected(old('natura', $voce?->natura) === $valore)>{{ $nome }}</option>@endforeach</select></div>
    @endif
    <div class="col-md-3">@include('partials.campo-sede', ['idCampo' => 'sede_id', 'valore' => $voce?->sede_id, 'vuoto' => "Tutta l'associazione"])</div>
    @if ($progetti->isNotEmpty())
        <div class="col-md-3"><label class="form-label" for="progetto_id">Progetto</label>
            <select class="form-select" id="progetto_id" name="progetto_id"><option value="">Nessuno</option>@foreach ($progetti as $progetto)<option value="{{ $progetto->id }}" @selected(old('progetto_id', $voce?->progetto_id) === $progetto->id)>{{ $progetto->nome }}</option>@endforeach</select></div>
    @endif
    <div class="col-12">
        <div class="form-check"><input class="form-check-input" type="checkbox" id="automatico" name="automatico" value="1" @checked(old('_token') === null ? $voce?->automatico : old('automatico'))><label class="form-check-label" for="automatico">Registra da solo quando arriva la data</label></div>
        <div class="form-text">Senza la spunta la data compare in prima nota e la registri tu con un clic. Se l'esercizio è chiuso resta sempre da registrare.</div>
        @if ($voce)<div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="attivo" name="attivo" value="1" @checked(old('_token') === null ? $voce->attivo : old('attivo'))><label class="form-check-label" for="attivo">Attivo</label></div>@endif
    </div>
</div>

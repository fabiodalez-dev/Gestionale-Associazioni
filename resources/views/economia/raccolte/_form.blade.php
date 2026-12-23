@csrf
<div class="row g-2">
    <div class="col-md-6"><label class="form-label" for="nome">Celebrazione, ricorrenza o campagna *</label><input type="text" class="form-control" id="nome" name="nome" maxlength="150" required value="{{ old('nome', $raccolta?->nome) }}"></div>
    <div class="col-6 col-md-3"><label class="form-label" for="dal">Dal *</label><input type="date" class="form-control" id="dal" name="dal" required value="{{ old('dal', $raccolta?->dal?->toDateString()) }}"></div>
    <div class="col-6 col-md-3"><label class="form-label" for="al">Al *</label><input type="date" class="form-control" id="al" name="al" required value="{{ old('al', $raccolta?->al?->toDateString()) }}"></div>
    <div class="col-md-6"><label class="form-label" for="luogo">Luogo</label><input type="text" class="form-control" id="luogo" name="luogo" maxlength="150" value="{{ old('luogo', $raccolta?->luogo) }}"></div>
    @if ($raccolta)
        <div class="col-md-6"><label class="form-label" for="depositata_il">Rendiconto depositato il</label><input type="date" class="form-control" id="depositata_il" name="depositata_il" value="{{ old('depositata_il', $raccolta->depositata_il?->toDateString()) }}"></div>
        <div class="col-12"><label class="form-label" for="relazione">Relazione illustrativa</label><textarea class="form-control" id="relazione" name="relazione" rows="6" maxlength="10000" placeholder="Come si è svolta la raccolta, che cosa è stato offerto, a che cosa serve il ricavato">{{ old('relazione', $raccolta->relazione) }}</textarea></div>
    @endif
    <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
</div>

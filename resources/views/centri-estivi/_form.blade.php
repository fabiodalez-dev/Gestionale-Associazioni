{{-- Campi del form centro estivo (#112): creazione o modifica. --}}
@php
    /** @var \App\Models\CentroEstivo $centro */
@endphp

<div class="row g-3">
    <div class="col-12 col-md-8">
        <label class="form-label" for="nome">Nome *</label>
        <input type="text" class="form-control @error('nome') is-invalid @enderror" id="nome" name="nome" maxlength="150" required
               value="{{ old('nome', $centro->nome) }}" placeholder="Es. Centro estivo ragazzi">
        @error('nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12 col-md-4">
        <label class="form-label" for="anno">Anno *</label>
        <input type="number" class="form-control @error('anno') is-invalid @enderror" id="anno" name="anno" min="2000" max="{{ now()->year + 2 }}" required
               value="{{ old('anno', $centro->anno) }}">
        @error('anno')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">È l'anno delle quote delle iscrizioni.</div>
    </div>
    <div class="col-12">
        <label class="form-label" for="descrizione">Descrizione</label>
        <textarea class="form-control @error('descrizione') is-invalid @enderror" id="descrizione" name="descrizione" rows="3" maxlength="5000">{{ old('descrizione', $centro->descrizione) }}</textarea>
        @error('descrizione')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12">
        <div class="form-check form-switch">
            <input type="hidden" name="attivo" value="0">
            <input class="form-check-input" type="checkbox" role="switch" value="1" id="attivo" name="attivo" @checked(old('attivo', $centro->attivo ?? true))>
            <label class="form-check-label" for="attivo">Attivo</label>
        </div>
    </div>
</div>

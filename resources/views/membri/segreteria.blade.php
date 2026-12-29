@extends('membri.pagina')

@section('title', __('Scrivi alla segreteria'))

@section('pagina')
@if ($impostazioni->attiva)
    <div class="card mb-4"><div class="card-body">
        @if ($impostazioni->istruzioni) <p class="text-break">{!! nl2br(e($impostazioni->istruzioni)) !!}</p> @endif
        <form method="POST" action="{{ $pagina->rotta('segreteria.store') }}" enctype="multipart/form-data">
            @csrf
            <div class="row g-3 mb-3">
                <div class="col-md-5">
                    <label class="form-label" for="argomento">{{ __('Di cosa si tratta') }}</label>
                    <select class="form-select" id="argomento" name="argomento" required>
                        @foreach ($argomenti as $codice => $nome)<option value="{{ $codice }}" @selected(old('argomento') === $codice)>{{ __($nome) }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-7">
                    <label class="form-label" for="oggetto">{{ __('Oggetto') }}</label>
                    <input type="text" class="form-control @error('oggetto') is-invalid @enderror" id="oggetto" name="oggetto" maxlength="150" required value="{{ old('oggetto') }}">
                    @error('oggetto')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="testo">{{ __('Messaggio') }}</label>
                <textarea class="form-control @error('testo') is-invalid @enderror" id="testo" name="testo" rows="5" maxlength="5000" required>{{ old('testo') }}</textarea>
                @error('testo')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="mb-3">
                <label class="form-label" for="file">{{ __('Allegato (facoltativo)') }}</label>
                <input type="file" class="form-control @error('file') is-invalid @enderror" id="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.odt">
                <div class="form-text">{{ __('PDF, immagine o documento, fino a 10 MB.') }}</div>
                @error('file')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <button type="submit" class="btn btn-primary">{{ __('Invia') }}</button>
        </form>
    </div></div>
@endif

@if ($richieste->isNotEmpty())
    <h2 class="h5">{{ __('Le tue richieste') }}</h2>
    @foreach ($richieste as $r)
        <details class="card mb-3" @if ($r->stato !== 'chiusa') open @endif>
            <summary class="card-header">
                <span class="fw-semibold text-break">{{ $r->oggetto }}</span>
                <span class="badge text-bg-{{ $r->stato === 'chiusa' ? 'secondary' : ($r->da_rispondere ? 'warning' : 'success') }} ms-1">{{ $r->stato !== 'chiusa' && ! $r->da_rispondere ? __('Risposta ricevuta') : __($stati[$r->stato] ?? $r->stato) }}</span>
                <span class="text-muted d-block">{{ __($argomenti[$r->argomento] ?? $r->argomento) }}</span>
            </summary>
            <div class="card-body">
                @foreach ($r->messaggi as $m)
                    <div class="border-start border-3 ps-3 mb-3 {{ $m->dalla_segreteria ? 'border-primary' : 'border-secondary' }}">
                        <div class="text-muted">{{ $m->dalla_segreteria ? __('Segreteria') : $m->autore }} · {{ $m->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}</div>
                        <div class="text-break">{!! nl2br(e($m->testo)) !!}</div>
                        @if ($file = $m->allegato())
                            <a href="{{ $pagina->rotta('segreteria.file', $m->id) }}"><i class="bi bi-paperclip me-1" aria-hidden="true"></i>{{ \App\Http\Controllers\AllegatiController::nomeAllegato($file) }}</a>
                        @endif
                    </div>
                @endforeach
                <form method="POST" action="{{ $pagina->rotta('segreteria.rispondi', $r->id) }}" enctype="multipart/form-data">
                    @csrf
                    <label class="form-label" for="testo-{{ $r->id }}">{{ $r->stato === 'chiusa' ? __('Scrivi ancora: la richiesta si riapre') : __('Aggiungi un messaggio') }}</label>
                    <textarea class="form-control mb-2" id="testo-{{ $r->id }}" name="testo" rows="2" maxlength="5000" required></textarea>
                    <label class="form-label" for="file-{{ $r->id }}">{{ __('Allegato (facoltativo)') }}</label>
                    <input type="file" class="form-control mb-2" id="file-{{ $r->id }}" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.odt">
                    <button type="submit" class="btn btn-outline-primary">{{ __('Invia') }}</button>
                </form>
            </div>
        </details>
    @endforeach
    {{ $richieste->links('pagination::bootstrap-5') }}
@endif
@endsection

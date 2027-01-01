@extends('layouts.app')

@section('title', 'Tutele')

@section('content')
    <a href="{{ route('accounts.show', $account) }}">Torna all’account</a>
    <h1 class="h3 my-3">Tutele di {{ $account->nome_completo }}</h1>

    <section class="card card-body mb-4" aria-labelledby="titolo-nuova-tutela">
        <h2 class="h5" id="titolo-nuova-tutela">Registra una tutela</h2>

        @if ($account->isAttivo() && $account->hasVerifiedEmail() && $minori->isNotEmpty())
            <form method="POST" action="{{ route('accounts.tutele.store', $account) }}" aria-labelledby="titolo-nuova-tutela">
                @csrf
                <div class="mb-3">
                    <label class="form-label" for="tutela-socio">Socio minorenne</label>
                    <select class="form-select" id="tutela-socio" name="socio_id" required>
                        <option value="">Scegli un socio</option>
                        @foreach ($minori as $minore)
                            <option value="{{ $minore->id }}" @selected(old('socio_id') === $minore->id)>
                                {{ $minore->nome_completo }} (n. {{ $minore->numero_socio }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-sm-6">
                        <label class="form-label" for="tutela-dal">Valida dal</label>
                        <input class="form-control" type="date" id="tutela-dal" name="valida_dal" required value="{{ old('valida_dal', \App\Support\OraItaliana::oggi()->toDateString()) }}">
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="tutela-al">Valida fino al (facoltativo)</label>
                        <input class="form-control" type="date" id="tutela-al" name="valida_al" value="{{ old('valida_al') }}">
                    </div>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="tutela-verificata" name="verificata" value="1" required>
                    <label class="form-check-label" for="tutela-verificata">Ho verificato l’identità e il rapporto di tutela.</label>
                </div>
                <button class="btn btn-primary" type="submit">Registra tutela</button>
            </form>
        @elseif (! $account->isAttivo() || ! $account->hasVerifiedEmail())
            <p class="mb-0">L’account deve essere attivo e avere un indirizzo email verificato.</p>
        @else
            <p class="mb-0">Nessun socio minorenne disponibile.</p>
        @endif
    </section>

    <h2 class="h5">Storico delle tutele</h2>
    <ul class="list-group mb-3">
        @forelse ($tutele as $tutela)
            <li class="list-group-item d-flex gap-3 justify-content-between align-items-center">
                <div>
                    <strong>{{ $tutela->socio?->nome_completo ?? 'Socio archiviato' }}</strong>
                    <div>Dal {{ $tutela->valida_dal->format('d/m/Y') }}{{ $tutela->valida_al ? ' al '.$tutela->valida_al->format('d/m/Y') : '' }}</div>
                    @if ($tutela->revocata_at)
                        <div>Revocata il {{ \App\Support\OraItaliana::di($tutela->revocata_at)?->format('d/m/Y') }}</div>
                    @endif
                </div>
                @if (! $tutela->revocata_at)
                    <form method="POST" action="{{ route('accounts.tutele.revoca', [$account, $tutela]) }}">
                        @csrf
                        @method('PATCH')
                        <button class="btn btn-outline-danger" type="submit">Revoca tutela</button>
                    </form>
                @endif
            </li>
        @empty
            <li class="list-group-item">Nessuna tutela registrata.</li>
        @endforelse
    </ul>
    {{ $tutele->links() }}
@endsection

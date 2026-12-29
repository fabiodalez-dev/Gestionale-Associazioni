@extends('layouts.app')

@section('title', 'Lettere ed etichette')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-envelope-paper me-2"></i>Lettere ed etichette</h1>
    <p class="text-muted mb-0">Per i soci senza email: una lettera ciascuno sulla carta intestata, le etichette per le buste e l'elenco per la consegna a mano.</p>
</div>

@can('create', \App\Models\Lettera::class)
<div class="card mb-4">
    <div class="card-header">Nuova lettera</div>
    <form method="POST" action="{{ route('lettere.store') }}" class="card-body">
        @csrf
        <div class="row g-3">
            @if ($riunione)
                <input type="hidden" name="riunione_id" value="{{ $riunione->id }}">
                <p class="mb-0">A chi: gli invitati a <strong>{{ $riunione->titolo }}</strong>. <a href="{{ route('lettere.index') }}">Scegli altri destinatari</a></p>
            @elseif ($solleciti)
                <input type="hidden" name="solleciti" value="{{ $solleciti }}">
                <p class="mb-0">A chi: i soci con la quota {{ $annoSolleciti }} da pagare. <a href="{{ route('lettere.index') }}">Scegli altri destinatari</a></p>
            @elseif ($rinnovi)
                <input type="hidden" name="rinnovi" value="1">
                <input type="hidden" name="anno" value="{{ $annoRinnovi }}">
                <p class="mb-0">A chi: i soci attivi senza tessera per il {{ $rinnovi }}. A chi non ha ancora la quota viene creata ora, come con le email della campagna. <a href="{{ route('lettere.index') }}">Scegli altri destinatari</a></p>
            @else
                @include('soci._destinatari')
            @endif
            <div class="col-12">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="solo_senza_email" name="solo_senza_email" value="1" @checked(old('_token') === null || old('solo_senza_email'))>
                    <label class="form-check-label" for="solo_senza_email">Solo a chi non riceve le email</label>
                </div>
            </div>
            <div class="col-12">
                <label class="form-label" for="oggetto">Oggetto</label>
                <input type="text" class="form-control" id="oggetto" name="oggetto" maxlength="200" required value="{{ old('oggetto', $oggetto) }}">
            </div>
            <div class="col-12">
                <label class="form-label" for="testo">Testo</label>
                <textarea class="form-control" id="testo" name="testo" rows="12" maxlength="10000" required data-dettatura>{{ old('testo', $testo) }}</textarea>
                @include('partials.dettatura')
                <div class="form-text">Segnaposto: @foreach (\App\Services\Lettere\LettereService::SEGNAPOSTO as $s)<code>{{ '{'.$s.'}' }}</code> @endforeach. <code>{IMPORTO}</code> vale solo per solleciti e rinnovi.</div>
            </div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Prepara le lettere</button></div>
        </div>
    </form>
</div>
@endcan

<div class="card"><div class="table-responsive">
    <table class="table align-middle mb-0">
        <thead><tr><th>Data</th><th>Oggetto</th><th>Soci</th><th>Preparata da</th></tr></thead>
        <tbody>
        @forelse ($elenco as $lettera)
            <tr>
                <td>{{ $lettera->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}</td>
                <td><a href="{{ route('lettere.show', $lettera) }}">{{ $lettera->oggetto }}</a></td>
                <td>{{ $lettera->destinatari_count }}</td>
                <td>{{ $lettera->creataDa?->nome_completo ?? '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="4" class="text-center text-muted py-4">Nessuna lettera preparata.</td></tr>
        @endforelse
        </tbody>
    </table>
</div></div>
<div class="mt-3">{{ $elenco->links() }}</div>
@endsection

@extends('area-soci.layouts.app')

@section('title', 'Rimborsi spese - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-receipt-cutoff me-2"></i>Rimborsi spese</h1>
        <p class="text-muted mb-0">Per le spese sostenute come volontario. Senza scontrino si rimborsano al massimo {{ \App\Models\RimborsoSpese::LIMITE_GIORNO }} € al giorno e {{ \App\Models\RimborsoSpese::LIMITE_MESE }} € al mese, solo per le spese ammesse dal direttivo.</p>
    </div>

    <div class="card mb-4"><div class="card-body">
        <h2 class="h5">Nuova richiesta</h2>
        <form method="POST" action="{{ route('area-soci.rimborsi.store') }}" enctype="multipart/form-data">
            @csrf
            <div class="mb-3"><label class="form-label" for="descrizione">Attività</label><input type="text" class="form-control" id="descrizione" name="descrizione" maxlength="200" required value="{{ old('descrizione') }}" placeholder="Es. trasporto pacchi alimentari, marzo"></div>
            @include('economia.rimborsi._voci')
            <div class="mb-3"><label class="form-label" for="file">Giustificativi</label><input type="file" class="form-control" id="file" name="file[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp"></div>
            @include('economia.rimborsi._conto', ['conto' => null])
            <div class="form-check mb-3"><input type="checkbox" class="form-check-input" id="dichiaro" name="dichiaro" value="1" required><label class="form-check-label" for="dichiaro">Dichiaro, sotto la mia responsabilità (artt. 46 e 76 D.P.R. 445/2000), di aver sostenuto queste spese per l'attività di volontariato.</label></div>
            <button type="submit" class="btn btn-primary">Invia richiesta</button>
        </form>
    </div></div>

    <h2 class="h5">Le mie richieste</h2>
    @forelse ($rimborsi as $rimborso)
        <div class="card mb-2"><div class="card-body d-flex justify-content-between flex-wrap gap-2">
            <div>{{ $rimborso->descrizione }}<div class="small text-muted">{{ \App\Support\OraItaliana::di($rimborso->created_at)?->format('d/m/Y') }}@if ($rimborso->motivazione) · {{ $rimborso->motivazione }}@endif</div></div>
            <div class="text-end">€ {{ number_format((float) $rimborso->totale, 2, ',', '.') }}<div class="small text-muted">{{ ['richiesto' => 'In attesa', 'approvato' => 'Approvato, da pagare', 'rifiutato' => 'Rifiutato', 'pagato' => 'Pagato il '.$rimborso->pagato_il?->format('d/m/Y')][$rimborso->stato] }}</div>
                @if ($rimborso->tipo === \App\Models\RimborsoSpese::TIPO_SPESE)<a class="small" href="{{ route('area-soci.rimborsi.distinta', $rimborso) }}"><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>Nota spese in PDF</a>@endif
            </div>
            @if ($rimborso->iban || $rimborso->ibanDalVolontario())
                <div class="w-100 small">@if ($rimborso->iban)Bonifico su {{ \App\Rules\Iban::mascherato($rimborso->iban) }}.@endif
                    @if ($rimborso->ibanDalVolontario())<details @if (old('conto_di') === $rimborso->id && $errors->hasAny(['iban', 'intestatario_conto'])) open @endif><summary>{{ $rimborso->iban ? 'Cambia il conto' : 'Scrivi l\'IBAN per il bonifico' }}</summary>
                        <form method="POST" action="{{ route('area-soci.rimborsi.iban', $rimborso) }}" class="mt-2">@csrf @method('PUT')
                            @include('economia.rimborsi._conto', ['conto' => $rimborso])
                            <button type="submit" class="btn btn-sm btn-outline-primary">Salva il conto</button>
                        </form></details>@endif
                </div>
            @endif
        </div></div>
    @empty
        <p class="text-muted">Nessuna richiesta.</p>
    @endforelse
    {{ $rimborsi->links() }}
@endsection

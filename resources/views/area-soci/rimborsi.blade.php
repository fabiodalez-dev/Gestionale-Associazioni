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
            @for ($i = 0; $i < 5; $i++)
                <fieldset class="border rounded p-2 mb-2">
                    <legend class="small text-muted mb-1">Spesa {{ $i + 1 }}</legend>
                    <div class="row g-2">
                        <div class="col-6 col-md-3"><label class="form-label small" for="v{{ $i }}d">Data</label><input type="date" class="form-control" id="v{{ $i }}d" name="voci[{{ $i }}][data]" value="{{ old("voci.$i.data") }}"></div>
                        <div class="col-6 col-md-3"><label class="form-label small" for="v{{ $i }}i">Importo</label><input type="number" step="0.01" min="0.01" class="form-control" id="v{{ $i }}i" name="voci[{{ $i }}][importo]" value="{{ old("voci.$i.importo") }}"></div>
                        <div class="col-md-6"><label class="form-label small" for="v{{ $i }}t">Che cosa</label><input type="text" class="form-control" id="v{{ $i }}t" name="voci[{{ $i }}][descrizione]" maxlength="200" value="{{ old("voci.$i.descrizione") }}"></div>
                        <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="v{{ $i }}a" name="voci[{{ $i }}][autocertificata]" value="1" @checked(old("voci.$i.autocertificata"))><label class="form-check-label" for="v{{ $i }}a">Senza giustificativo, la autocertifico</label></div></div>
                    </div>
                </fieldset>
            @endfor
            <div class="mb-3"><label class="form-label" for="file">Giustificativi</label><input type="file" class="form-control" id="file" name="file[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp"></div>
            <div class="form-check mb-3"><input type="checkbox" class="form-check-input" id="dichiaro" name="dichiaro" value="1" required><label class="form-check-label" for="dichiaro">Dichiaro, sotto la mia responsabilità (artt. 46 e 76 D.P.R. 445/2000), di aver sostenuto queste spese per l'attività di volontariato.</label></div>
            <button type="submit" class="btn btn-primary">Invia richiesta</button>
        </form>
    </div></div>

    <h2 class="h5">Le mie richieste</h2>
    @forelse ($rimborsi as $rimborso)
        <div class="card mb-2"><div class="card-body d-flex justify-content-between flex-wrap gap-2">
            <div>{{ $rimborso->descrizione }}<div class="small text-muted">{{ $rimborso->created_at?->format('d/m/Y') }}@if ($rimborso->motivazione) · {{ $rimborso->motivazione }}@endif</div></div>
            <div class="text-end">€ {{ number_format((float) $rimborso->totale, 2, ',', '.') }}<div class="small text-muted">{{ ['richiesto' => 'In attesa', 'approvato' => 'Approvato, da pagare', 'rifiutato' => 'Rifiutato', 'pagato' => 'Pagato il '.$rimborso->pagato_il?->format('d/m/Y')][$rimborso->stato] }}</div></div>
        </div></div>
    @empty
        <p class="text-muted">Nessuna richiesta.</p>
    @endforelse
    {{ $rimborsi->links() }}
@endsection

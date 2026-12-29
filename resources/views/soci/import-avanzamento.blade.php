@extends('layouts.app')

@section('title', 'Import soci in corso - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-hourglass-split me-2"></i>Import in corso: {{ $importazione->nome_file }}</h1>
        <a href="{{ route('importazioni.index') }}" class="btn btn-outline-secondary"><i class="bi bi-clock-history me-1"></i>Storico importazioni</a>
    </div>

    <div class="card mb-3" id="importAvanzamento"
         data-passo="{{ route('soci.import.passo', $importazione) }}">
        <div class="card-body">
            <p class="mb-2">
                Il file viene importato a blocchi di {{ \App\Services\Importazioni\ImportSociABlocchi::RIGHE_PER_BLOCCO }} righe.
                Se chiudi o ricarichi la pagina, l'import riprende da dove era arrivato.
            </p>
            <div class="progress mb-2" role="progressbar" aria-label="Avanzamento dell'import"
                 aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $importazione->percentuale() }}" id="importBarra" style="height: 1.25rem">
                <div class="progress-bar progress-bar-striped progress-bar-animated" style="width: {{ $importazione->percentuale() }}%">{{ $importazione->percentuale() }}%</div>
            </div>
            <p class="small text-muted mb-0" id="importStato" aria-live="polite">
                Righe lette: <span data-campo="righe_lette">{{ $importazione->righe_lette }}</span>
                @if ($importazione->righe_totali)
                    di circa {{ max(0, $importazione->righe_totali - 1) }}
                @endif
                — create <span data-campo="create">{{ $importazione->create }}</span>,
                aggiornate <span data-campo="aggiornate">{{ $importazione->aggiornate }}</span>,
                invariate <span data-campo="invariate">{{ $importazione->invariate }}</span>,
                scartate <span data-campo="scartate">{{ $importazione->scartate }}</span>
            </p>
            <div class="alert alert-danger mt-3 d-none" id="importErrore" role="alert">
                Il blocco non è andato a buon fine e non ha scritto nulla. Puoi riprovare: l'import riparte da quel blocco.
            </div>
        </div>
    </div>

    <div class="d-flex gap-2 flex-wrap mb-4">
        <form method="POST" action="{{ route('soci.import.passo', $importazione) }}">
            @csrf
            <button type="submit" class="btn btn-primary" id="importContinua">
                <i class="bi bi-play-fill me-1"></i>Continua
            </button>
        </form>
        <form method="POST" action="{{ route('soci.import.interrompi', $importazione) }}" id="importInterrompi">
            @csrf
            <button type="submit" class="btn btn-outline-danger"><i class="bi bi-stop-fill me-1"></i>Interrompi</button>
        </form>
    </div>
@endsection

@push('scripts')
<script @cspNonce>
(function () {
    const box = document.getElementById('importAvanzamento');
    const barra = document.getElementById('importBarra');
    const errore = document.getElementById('importErrore');
    const continua = document.getElementById('importContinua');
    const token = document.querySelector('meta[name="csrf-token"]')?.content
        || document.querySelector('input[name="_token"]')?.value;

    function aggiorna(dati) {
        barra.setAttribute('aria-valuenow', dati.percentuale);
        barra.firstElementChild.style.width = dati.percentuale + '%';
        barra.firstElementChild.textContent = dati.percentuale + '%';
        box.querySelectorAll('[data-campo]').forEach(function (el) {
            el.textContent = dati[el.dataset.campo];
        });
    }

    function passo() {
        errore.classList.add('d-none');
        continua.disabled = true;

        fetch(box.dataset.passo, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token },
            credentials: 'same-origin',
        })
            .then(function (r) {
                if (!r.ok) { throw new Error('HTTP ' + r.status); }
                return r.json();
            })
            .then(function (dati) {
                aggiorna(dati);
                if (dati.completata) {
                    window.location.href = dati.url_dettaglio;
                } else {
                    passo();
                }
            })
            .catch(function () {
                errore.classList.remove('d-none');
                continua.disabled = false;
            });
    }

    continua.closest('form').addEventListener('submit', function (e) {
        e.preventDefault();
        passo();
    });

    document.getElementById('importInterrompi').addEventListener('submit', function (e) {
        if (!confirm('Interrompere l\'import? Le righe già importate restano, il file caricato viene cancellato.')) {
            e.preventDefault();
        }
    });

    passo();
})();
</script>
@endpush

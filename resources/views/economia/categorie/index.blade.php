@extends('layouts.app')

@section('title', 'Categorie della prima nota')

@php
    $aliquote = \App\Models\CategoriaMovimento::ALIQUOTE_IVA;
    $codiciEsenzione = \App\Models\CategoriaMovimento::NATURE_IVA;
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2"><i class="bi bi-tags me-2"></i>Categorie della prima nota</h1>
        <p class="text-muted mb-0">Ogni categoria è istituzionale o commerciale; le commerciali hanno l'aliquota IVA o il codice di esenzione.</p>
    </div>
    <div class="btn-toolbar gap-2">
        <a href="{{ route('prima-nota.index') }}" class="btn btn-outline-secondary"><i class="bi bi-journal-text me-1"></i>Prima nota</a>
        @can('create', \App\Models\CategoriaMovimento::class)
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#categoriaModal" id="btnNuovaCategoria">
                <i class="bi bi-plus-lg me-1"></i>Nuova categoria
            </button>
        @endcan
    </div>
</div>

<div class="alert alert-light border small">
    <i class="bi bi-info-circle me-1"></i>I movimenti di una categoria commerciale registrano imponibile e IVA scorporati dall'importo lordo al momento del salvataggio: cambiare natura o aliquota di una categoria vale per i movimenti nuovi, non riscrive quelli già registrati.
</div>

<div class="table-responsive">
    <table class="table table-hover align-middle">
        <thead>
            <tr>
                <th>Nome</th>
                <th>Tipo</th>
                <th>Natura</th>
                <th>IVA</th>
                <th class="text-end">IVA detraibile</th>
                <th class="text-end">Movimenti</th>
                <th class="text-end">Azioni</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($categorie as $categoria)
                <tr>
                    <td>
                        {{ $categoria->nome }}
                        @if ($categoria->isAutomatica())
                            <span class="badge bg-secondary ms-1" title="Usata dai movimenti automatici dei pagamenti">auto</span>
                        @endif
                    </td>
                    <td>{{ ucfirst($categoria->tipo) }}</td>
                    <td>
                        @if ($categoria->isCommerciale())
                            <span class="badge bg-warning-subtle text-warning-emphasis">Commerciale</span>
                        @else
                            <span class="badge bg-light text-dark border">Istituzionale</span>
                        @endif
                    </td>
                    <td>
                        @if ($categoria->isCommerciale())
                            <span title="{{ $categoria->natura_iva ? ($codiciEsenzione[$categoria->natura_iva] ?? '') : '' }}">{{ $categoria->etichettaIva() }}</span>
                        @else
                            <span class="text-muted">—</span>
                        @endif
                    </td>
                    <td class="text-end">
                        {{ $categoria->isCommerciale() && $categoria->tipo === \App\Models\CategoriaMovimento::TIPO_USCITA ? $categoria->detraibilita_iva.'%' : '—' }}
                    </td>
                    <td class="text-end">{{ $categoria->movimenti_count }}</td>
                    <td class="text-end text-nowrap">
                        @can('update', $categoria)
                            <button type="button"
                                    class="btn btn-sm btn-outline-secondary btn-edit-categoria"
                                    aria-label="Modifica {{ $categoria->nome }}"
                                    data-update-url="{{ route('categorie-movimento.update', $categoria) }}"
                                    data-nome="{{ $categoria->nome }}"
                                    data-tipo="{{ $categoria->tipo }}"
                                    data-natura="{{ $categoria->natura }}"
                                    data-aliquota="{{ $categoria->aliquota_iva !== null ? (int) $categoria->aliquota_iva : '' }}"
                                    data-natura-iva="{{ $categoria->natura_iva }}"
                                    data-detraibilita="{{ $categoria->detraibilita_iva }}"
                                    data-automatica="{{ $categoria->isAutomatica() ? '1' : '0' }}">
                                <i class="bi bi-pencil"></i>
                            </button>
                        @endcan
                        @if (! $categoria->isAutomatica() && $categoria->movimenti_count === 0)
                            @can('delete', $categoria)
                                <form method="POST" action="{{ route('categorie-movimento.destroy', $categoria) }}" class="d-inline"
                                      data-conferma="Eliminare questa categoria?">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Elimina {{ $categoria->nome }}"><i class="bi bi-trash"></i></button>
                                </form>
                            @endcan
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-muted py-4">Nessuna categoria.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

@if (auth()->user()?->can('create', \App\Models\CategoriaMovimento::class) || $categorie->contains(fn ($c) => auth()->user()?->can('update', $c)))
<div class="modal fade" id="categoriaModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('categorie-movimento.store') }}" class="modal-content" id="categoriaForm">
            @csrf
            <input type="hidden" name="_method" value="POST" id="categoriaMethod">
            <div class="modal-header">
                <h5 class="modal-title" id="categoriaModalTitle">Nuova categoria</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
            </div>
            <div class="modal-body">
                @if ($errors->any())
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            @foreach ($errors->all() as $errore)
                                <li>{{ $errore }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                <div class="mb-3">
                    <label for="campoNome" class="form-label">Nome *</label>
                    <input type="text" name="nome" id="campoNome" class="form-control" maxlength="100" value="{{ old('nome') }}" required>
                    <div class="form-text d-none" id="notaAutomatica">Categoria dei movimenti automatici: nome e tipo non si cambiano.</div>
                </div>
                <div class="mb-3">
                    <label for="campoTipo" class="form-label">Tipo *</label>
                    <select name="tipo" id="campoTipo" class="form-select" required>
                        @foreach (\App\Models\CategoriaMovimento::TIPI as $tipo)
                            <option value="{{ $tipo }}" @selected(old('tipo') === $tipo)>{{ ucfirst($tipo) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3">
                    <label for="campoNatura" class="form-label">Natura *</label>
                    <select name="natura" id="campoNatura" class="form-select" required>
                        <option value="istituzionale" @selected(old('natura', 'istituzionale') === 'istituzionale')>Istituzionale</option>
                        <option value="commerciale" @selected(old('natura') === 'commerciale')>Commerciale (con IVA)</option>
                    </select>
                </div>
                <div id="campiIva">
                    <div class="mb-3">
                        <label for="campoAliquota" class="form-label">Aliquota IVA *</label>
                        <select name="aliquota_iva" id="campoAliquota" class="form-select">
                            @foreach ($aliquote as $aliquota)
                                <option value="{{ $aliquota }}" @selected((string) old('aliquota_iva', '22') === (string) $aliquota)>
                                    {{ $aliquota === 0 ? '0% — esente, non imponibile o fuori campo' : $aliquota.'%' }}
                                </option>
                            @endforeach
                        </select>
                        <div class="form-text">L'importo dei movimenti è il lordo: imponibile e IVA si scorporano al salvataggio.</div>
                    </div>
                    <div class="mb-3" id="gruppoNaturaIva">
                        <label for="campoNaturaIva" class="form-label">Codice di esenzione *</label>
                        <select name="natura_iva" id="campoNaturaIva" class="form-select">
                            @foreach ($codiciEsenzione as $codice => $descrizione)
                                <option value="{{ $codice }}" @selected(old('natura_iva') === $codice)>{{ $descrizione }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">I codici "Natura" della fattura elettronica.</div>
                    </div>
                    <div class="mb-3" id="gruppoDetraibilita">
                        <label for="campoDetraibilita" class="form-label">IVA detraibile (%)</label>
                        <input type="number" name="detraibilita_iva" id="campoDetraibilita" class="form-control" min="0" max="100" step="1" value="{{ old('detraibilita_iva', 100) }}">
                        <div class="form-text">Quota dell'IVA sugli acquisti che si può detrarre; chiedi conferma a chi segue la contabilità.</div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annulla</button>
                <button type="submit" class="btn btn-primary">Salva</button>
            </div>
        </form>
    </div>
</div>
@endif
@endsection

@push('scripts')
<script @cspNonce>
(function () {
    var modalEl = document.getElementById('categoriaModal');
    if (!modalEl) return;

    var modal = window.bootstrap ? new bootstrap.Modal(modalEl) : null;
    var form = document.getElementById('categoriaForm');
    var methodField = document.getElementById('categoriaMethod');
    var title = document.getElementById('categoriaModalTitle');
    var storeUrl = @json(route('categorie-movimento.store'));
    var campoNome = document.getElementById('campoNome');
    var campoTipo = document.getElementById('campoTipo');
    var campoNatura = document.getElementById('campoNatura');
    var campoAliquota = document.getElementById('campoAliquota');
    var campoNaturaIva = document.getElementById('campoNaturaIva');
    var campoDetraibilita = document.getElementById('campoDetraibilita');
    var notaAutomatica = document.getElementById('notaAutomatica');

    function aggiornaCampi() {
        var commerciale = campoNatura.value === 'commerciale';
        document.getElementById('campiIva').classList.toggle('d-none', !commerciale);
        document.getElementById('gruppoNaturaIva').classList.toggle('d-none', campoAliquota.value !== '0');
        document.getElementById('gruppoDetraibilita').classList.toggle('d-none', campoTipo.value !== 'uscita');
    }

    function bloccaNomeTipo(bloccati) {
        campoNome.readOnly = bloccati;
        // Una select non ha readonly: si mostra solo l'opzione corrente
        Array.prototype.forEach.call(campoTipo.options, function (opt) {
            opt.disabled = bloccati && opt.value !== campoTipo.value;
        });
        notaAutomatica.classList.toggle('d-none', !bloccati);
    }

    [campoNatura, campoAliquota, campoTipo].forEach(function (campo) {
        campo.addEventListener('change', aggiornaCampi);
    });
    aggiornaCampi();

    var btnNuova = document.getElementById('btnNuovaCategoria');
    if (btnNuova) {
        btnNuova.addEventListener('click', function () {
            form.action = storeUrl;
            methodField.value = 'POST';
            title.textContent = 'Nuova categoria';
            form.reset();
            bloccaNomeTipo(false);
            aggiornaCampi();
        });
    }

    document.querySelectorAll('.btn-edit-categoria').forEach(function (btn) {
        btn.addEventListener('click', function () {
            form.action = btn.dataset.updateUrl;
            methodField.value = 'PUT';
            title.textContent = 'Modifica categoria';
            campoNome.value = btn.dataset.nome || '';
            campoTipo.value = btn.dataset.tipo || 'entrata';
            campoNatura.value = btn.dataset.natura || 'istituzionale';
            campoAliquota.value = btn.dataset.aliquota !== '' ? btn.dataset.aliquota : '22';
            if (btn.dataset.naturaIva) campoNaturaIva.value = btn.dataset.naturaIva;
            campoDetraibilita.value = btn.dataset.detraibilita || '100';
            bloccaNomeTipo(btn.dataset.automatica === '1');
            aggiornaCampi();
            if (modal) modal.show();
        });
    });

    @if ($errors->any())
        if (modal) modal.show();
    @endif
})();
</script>
@endpush

<div class="d-flex flex-wrap gap-2 mb-3">
    <a href="{{ route('beneficiari.consegna') }}" class="btn btn-sm {{ request()->routeIs('beneficiari.consegna', 'beneficiari.ritiro') ? 'btn-primary' : 'btn-outline-secondary' }}">Registra un servizio</a>
    @can('viewAny', \App\Models\Beneficiario::class)
        <a href="{{ route('beneficiari.index') }}" class="btn btn-sm {{ request()->routeIs('beneficiari.index', 'beneficiari.edit', 'beneficiari.create') ? 'btn-primary' : 'btn-outline-secondary' }}">Schede</a>
        <a href="{{ route('beneficiari.numeri') }}" class="btn btn-sm {{ request()->routeIs('beneficiari.numeri') ? 'btn-primary' : 'btn-outline-secondary' }}">Numeri e servizi</a>
    @endcan
</div>

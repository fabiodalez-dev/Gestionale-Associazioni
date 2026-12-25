{{-- Voci di un mese o di un gruppo a parte. $campo: centesimi (previsto) o pieno (importo intero). --}}
<div class="table-responsive"><table class="table table-sm align-middle mb-0">
    <thead><tr><th>Voce</th><th>Da dove</th><th>Data</th><th class="text-end">Importo</th></tr></thead>
    <tbody>
        @foreach ($voci as $voce)
            <tr>
                <td class="text-break">{{ $voce['descrizione'] }}@if ($voce['numero'] > 1) ({{ $voce['numero'] }} voci)@endif</td>
                <td>{{ \App\Services\Economia\PrevisioneCassa::FONTI[$voce['fonte']] }}</td>
                <td class="text-nowrap">{{ $voce['data']?->format('d/m/Y') ?? '—' }}</td>
                <td class="text-end text-nowrap {{ $voce[$campo] < 0 ? 'text-danger' : 'text-success' }}">{{ $euro($voce[$campo]) }}@if ($campo === 'centesimi' && $voce['pieno'] !== $voce['centesimi'])<span class="d-block small text-muted">su {{ $euro($voce['pieno']) }}</span>@endif</td>
            </tr>
        @endforeach
    </tbody>
</table></div>

{{-- Ore di volontari iscritti nel registro ancora senza valore: chi legge la somma deve saperlo --}}
@if ($mancanti > 0)
    <p class="text-warning-emphasis mb-2" data-ore-senza-tariffa>{{ rtrim(rtrim(number_format((float) $mancanti, 2, ',', '.'), '0'), ',') }} ore di iscritti nel registro non hanno una tariffa: il loro valore qui non c'è.
        @can('viewAny', \App\Models\Mansione::class)<a href="{{ route('valore-ore.index', array_filter(['dal' => $dal, 'al' => $al])) }}">Completa in «Valore delle ore»</a>@endcan
    </p>
@endif

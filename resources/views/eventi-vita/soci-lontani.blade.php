@extends('layouts.app')

@section('title', 'Soci che non si vedono')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0">Soci che non si vedono</h1>
    @if ($attivo && $puoScrivere && ! $contattati && $soci->total() > 0)
        <a href="{{ route('comunicazioni.index', ['a' => \App\Services\EventiVita\SociLontani::DESTINATARI, 'id' => $mesi]) }}" class="btn btn-primary">Scrivi a tutti</a>
    @endif
</div>

@if (! $attivo)
    <div class="card"><div class="card-body">
        <p>L'elenco mostra i soci attivi che da qualche mese non partecipano a eventi, corsi, turni, riunioni e non entrano in sede. Di ognuno si vede solo la data dell'ultima volta: nessun punteggio.</p>
        <p>Riguarda le abitudini delle persone, quindi è spento. Prima di accenderlo fallo leggere a chi segue la privacy: l'informativa deve parlarne.</p>
        @if ($puoAccendere)
            @if ($testoProprio)
                <div class="alert alert-warning">L'associazione ha un'informativa scritta da voi. Aggiungi questa frase tra le finalità:<br><em>{{ \App\Http\Controllers\EventiVita\SociLontaniController::INFORMATIVA }}</em></div>
            @else
                <p>L'informativa predefinita si aggiorna da sola.</p>
            @endif
            <form method="POST" action="{{ route('soci-lontani.impostazioni') }}">@csrf @method('PUT')<input type="hidden" name="soci_lontani" value="1"><button type="submit" class="btn btn-primary">Accendi l'elenco</button></form>
        @else
            <p class="mb-0">Lo accende chi configura l'associazione.</p>
        @endif
    </div></div>
@else
    <form method="GET" action="{{ route('soci-lontani.index') }}" class="row g-2 align-items-end mb-3">
        <div class="col-sm-auto">
            <label class="form-label" for="mesi">Non si vedono da</label>
            <select class="form-select" id="mesi" name="mesi">@foreach (\App\Services\EventiVita\SociLontani::MESI as $m)<option value="{{ $m }}" @selected($m === $mesi)>{{ $m === 12 ? 'un anno' : $m.' mesi' }}</option>@endforeach</select>
        </div>
        <div class="col-sm-auto">
            <label class="form-label" for="mostra">Mostra</label>
            <select class="form-select" id="mostra" name="mostra"><option value="">Da contattare</option><option value="contattati" @selected($contattati)>Già contattati</option></select>
        </div>
        <div class="col-sm-auto"><button type="submit" class="btn btn-outline-primary">Aggiorna</button></div>
    </form>
    <p class="form-text">Contano eventi, corsi in cui sono iscritti, turni, riunioni, convocazioni, spazi prenotati e ingressi in sede. Chi si è iscritto dopo l'inizio del periodo non compare.</p>
    @if ($soci->isEmpty())
        <div class="card"><div class="card-body text-center text-muted py-5">{{ $contattati ? 'Nessun socio contattato in questo periodo.' : 'Nessuno da contattare: si sono visti tutti.' }}</div></div>
    @else
        <form method="POST" action="{{ route('soci-lontani.contattati') }}">
            @csrf
            <input type="hidden" name="mesi" value="{{ $mesi }}">
            @if ($contattati)<input type="hidden" name="togli" value="1">@endif
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span>{{ $soci->total() === 1 ? 'Un socio' : $soci->total().' soci' }}</span>
                    @can('soci.update')
                    <div class="d-flex flex-wrap align-items-center gap-3">
                        <div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="selezionaTutti"><label class="form-check-label" for="selezionaTutti">Tutti quelli in pagina</label></div>
                        <button type="submit" class="btn btn-sm btn-outline-primary">{{ $contattati ? 'Togli il segno' : 'Segna contattati' }}</button>
                    </div>
                    @endcan
                </div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead><tr>@can('soci.update')<th><span class="visually-hidden">Scegli</span></th>@endcan<th>Socio</th><th>Ultima volta</th>@if ($conTessere)<th>Tessera</th>@endif<th>{{ $contattati ? 'Contattato' : 'Recapiti' }}</th></tr></thead>
                        <tbody>
                            @foreach ($soci as $s)
                                <tr>
                                    @can('soci.update')<td><input class="form-check-input socio-check" type="checkbox" name="soci[]" value="{{ $s->id }}" aria-label="Scegli {{ $s->nome_completo }}"></td>@endcan
                                    <td><a href="{{ route('soci.show', $s) }}">{{ $s->cognome }} {{ $s->nome }}</a></td>
                                    <td>{{ $s->ultima_partecipazione ? \Illuminate\Support\Carbon::parse($s->ultima_partecipazione)->format('d/m/Y') : 'Mai registrata' }}</td>
                                    @if ($conTessere)<td>@if ($s->tessera_a_posto) A posto @else <span class="badge text-bg-warning">Da rinnovare</span> @endif</td>@endif
                                    <td>
                                        @if ($contattati) {{ $s->contattato_il?->timezone('Europe/Rome')->format('d/m/Y') }}{{ $s->contattato_da ? ', '.$s->contattato_da : '' }}
                                        @else {{ implode(' · ', array_filter([$s->telefono, $s->email])) ?: '—' }} @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($soci->hasPages())<div class="card-footer">{{ $soci->links('pagination::bootstrap-5') }}</div>@endif
            </div>
        </form>
        @push('scripts')
            <script @cspNonce>
                document.getElementById('selezionaTutti')?.addEventListener('change', function () {
                    document.querySelectorAll('.socio-check').forEach((c) => { c.checked = this.checked; });
                });
            </script>
        @endpush
    @endif
    @if ($puoAccendere)
        <form method="POST" action="{{ route('soci-lontani.impostazioni') }}" class="mt-4">@csrf @method('PUT')<input type="hidden" name="soci_lontani" value="0"><button type="submit" class="btn btn-sm btn-outline-secondary">Spegni questo elenco</button></form>
    @endif
@endif
@endsection

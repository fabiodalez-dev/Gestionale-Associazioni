@extends('layouts.app')

@section('title', $mezzo->nome.' - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2"><i class="bi bi-truck me-2"></i>{{ $mezzo->nome }}</h1>
            <p class="text-muted mb-0">{{ $mezzo->targa ?: 'Senza targa' }} · {{ $mezzo->chilometri === null ? 'chilometri non scritti' : number_format($mezzo->chilometri, 0, ',', '.').' km' }}</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('mezzi.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Mezzi</a>
            <a href="{{ route('attrezzature.show', $mezzo) }}" class="btn btn-outline-secondary">Scheda e controlli</a>
        </div>
    </div>

    @if ($mezzo->fermo())
        <p class="alert alert-warning">Il mezzo è fermo: non può partire.{{ $aperto !== null ? ' Il rientro si registra come sempre.' : '' }}</p>
    @endif

    @if ($inPrestito && $aperto === null)
        <p class="alert alert-warning">Il mezzo è in prestito: per farlo partire registra prima la restituzione.</p>
    @endif

    @if ($aperto !== null)
        <div class="card mb-4" id="in-viaggio">
            <div class="card-body">
                <h2 class="h5"><span class="badge bg-primary me-2">In viaggio</span>{{ $aperto->nomeAutista() }}</h2>
                <p>Partenza {{ $aperto->partito_il->format('d/m/Y H:i') }}, {{ number_format($aperto->km_partenza, 0, ',', '.') }} km.
                    {{ $aperto->motivo }}@if ($aperto->progetto) · {{ $aperto->progetto->nome }}@endif</p>
                @can('update', $aperto)
                    <form method="POST" action="{{ route('mezzi.rientra', $aperto) }}" class="row g-2">
                        @csrf @method('PUT')
                        <div class="col-sm-6 col-lg-4">
                            <label class="form-label" for="km_rientro">Chilometri al rientro</label>
                            <input type="number" inputmode="numeric" class="form-control form-control-lg" id="km_rientro" name="km_rientro" min="{{ max($aperto->km_partenza, (int) $mezzo->chilometri) }}" max="9999999" required value="{{ old('km_rientro') }}">
                        </div>
                        <div class="col-sm-6 col-lg-4">
                            <label class="form-label" for="rientrato_il">Rientro</label>
                            <input type="datetime-local" class="form-control form-control-lg" id="rientrato_il" name="rientrato_il" @if (old('rientrato_il') === null) data-adesso @endif required value="{{ old('rientrato_il', $adesso) }}">
                        </div>
                        <div class="col-12"><button type="submit" class="btn btn-primary btn-lg">Registra il rientro</button></div>
                    </form>
                @endcan
                @can('delete', $aperto)
                    <form method="POST" action="{{ route('mezzi.viaggi.destroy', $aperto) }}" class="mt-3" data-conferma="Annullare questa partenza?">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-outline-danger">Annulla la partenza</button>
                    </form>
                @endcan
            </div>
        </div>
    @elseif ($parte)
        <div class="card mb-4" id="partenza">
            <div class="card-body">
                <h2 class="h5">Nuovo viaggio</h2>
                <form method="POST" action="{{ route('mezzi.parte', $mezzo) }}" class="row g-3">
                    @csrf
                    <div class="col-md-6">
                        <label class="form-label" for="socio_id">Chi guida</label>
                        <select class="form-select" id="socio_id" name="socio_id">
                            <option value="">Non è un socio</option>
                            @foreach ($soci as $s)
                                <option value="{{ $s->id }}" @selected(old('socio_id') === $s->id)>{{ $s->cognome }} {{ $s->nome }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="autista">Nome, se non è un socio</label>
                        <input type="text" class="form-control" id="autista" name="autista" maxlength="150" value="{{ old('autista') }}">
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="km_partenza">Chilometri alla partenza</label>
                        <input type="number" inputmode="numeric" class="form-control" id="km_partenza" name="km_partenza" min="{{ (int) $mezzo->chilometri }}" max="9999999" required value="{{ old('km_partenza', $mezzo->chilometri) }}">
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="partito_il">Partenza</label>
                        <input type="datetime-local" class="form-control" id="partito_il" name="partito_il" @if (old('partito_il') === null) data-adesso @endif required value="{{ old('partito_il', $adesso) }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="motivo">Motivo</label>
                        <input type="text" class="form-control" id="motivo" name="motivo" maxlength="255" required value="{{ old('motivo') }}" aria-describedby="motivo-aiuto">
                        <div class="form-text" id="motivo-aiuto">Non scrivere i nomi delle persone accompagnate.</div>
                    </div>
                    @if ($progetti->isNotEmpty())
                        <div class="col-md-6">
                            <label class="form-label" for="progetto_id">Progetto (facoltativo)</label>
                            <select class="form-select" id="progetto_id" name="progetto_id">
                                <option value="">Nessuno</option>
                                @foreach ($progetti as $p)
                                    <option value="{{ $p->id }}" @selected(old('progetto_id') === $p->id)>{{ $p->nome }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                    <div class="col-12"><button type="submit" class="btn btn-primary btn-lg">Registra la partenza</button></div>
                </form>
            </div>
        </div>
    @endif

    <h2 class="h4">Viaggi fatti</h2>
    @if ($viaggi->isEmpty())
        <p class="text-muted">Nessun viaggio finito.</p>
    @else
        <div class="table-responsive">
            <table class="table align-middle" id="viaggi">
                <thead><tr><th>Partenza</th><th>Rientro</th><th>Chi guidava</th><th>Motivo</th><th class="text-end">Chilometri</th><th class="text-end">Azioni</th></tr></thead>
                <tbody>
                    @foreach ($viaggi as $v)
                        <tr>
                            <td>{{ $v->partito_il->format('d/m/Y H:i') }}</td>
                            <td>{{ $v->rientrato_il->format('d/m/Y H:i') }}</td>
                            <td>{{ $v->nomeAutista() }}</td>
                            <td>{{ $v->motivo ?? '—' }}@if ($v->progetto)<div class="small text-muted">{{ $v->progetto->nome }}</div>@endif</td>
                            <td class="text-end">{{ number_format($v->km_rientro - $v->km_partenza, 0, ',', '.') }} km<div class="small text-muted">da {{ number_format($v->km_partenza, 0, ',', '.') }} a {{ number_format($v->km_rientro, 0, ',', '.') }}</div></td>
                            <td class="text-end">
                                {{-- Si corregge solo l'ultimo: i chilometri degli altri sono già serviti --}}
                                @if ($aperto === null && $loop->first && $viaggi->onFirstPage() && auth()->user()?->can('delete', $v))
                                    <form method="POST" action="{{ route('mezzi.viaggi.destroy', $v) }}" data-conferma="Eliminare questo viaggio? I chilometri del mezzo tornano a quelli di prima.">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-outline-danger" title="Elimina"><i class="bi bi-trash"></i><span class="visually-hidden">Elimina il viaggio del {{ $v->partito_il->format('d/m/Y H:i') }}</span></button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $viaggi->links() }}</div>
    @endif
@endsection

@if ($aperto !== null || $parte)
    @push('scripts')
        {{-- La pagina può restare aperta per tutto il viaggio: finché nessuno scrive l'ora, è quella attuale --}}
        <script @cspNonce>
            (function () {
                var campo = document.querySelector('[data-adesso]');
                if (!campo) return;
                var server = {{ now()->getTimestampMs() }}, apertura = Date.now(), toccato = false;
                function aggiorna() {
                    if (toccato) return;
                    campo.value = new Date(server + Date.now() - apertura).toLocaleString('sv-SE', { timeZone: 'Europe/Rome' }).slice(0, 16).replace(' ', 'T');
                }
                campo.addEventListener('input', function () { toccato = true; });
                document.addEventListener('visibilitychange', aggiorna);
                window.addEventListener('pageshow', aggiorna);
                window.addEventListener('focus', aggiorna);
                campo.form.addEventListener('submit', aggiorna);
            })();
        </script>
    @endpush
@endif

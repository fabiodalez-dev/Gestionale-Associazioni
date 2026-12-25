{{-- Dimissioni chieste online: richieste aperte e impostazioni. --}}
@if ($richieste->isNotEmpty())
<div class="card mb-4">
    <div class="card-header">Dimissioni chieste online</div>
    <ul class="list-group list-group-flush">
        @foreach ($richieste as $r)
            <li class="list-group-item">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <a href="{{ route('soci.show', $r->socio_id) }}" class="fw-semibold">{{ $r->socio?->nome_completo }}</a>
                        <div class="text-muted">Chieste il {{ $r->confermata_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}@if ($r->da_tutore) da {{ $r->richiedente ?? 'chi ne ha la tutela' }}@endif</div>
                    </div>
                    @can('update', $r)
                        <div class="d-flex flex-wrap gap-2">
                            <a href="{{ route('cessazioni.index', ['recesso' => $r->id]) }}" class="btn btn-primary">Registra la cessazione</a>
                            <form method="POST" action="{{ route('cessazioni.recesso.ritirata', $r) }}" data-conferma="Segnare la richiesta come ritirata? Il socio resta com'è e chi ha chiesto riceve un'email.">@csrf<button type="submit" class="btn btn-outline-secondary">Segna come ritirata</button></form>
                        </div>
                    @endcan
                </div>
                @if ($r->motivo) <div class="mt-2 text-break">{!! nl2br(e($r->motivo)) !!}</div> @endif
                @if (in_array($r->id, $autoriNonValidi, true)) <div class="mt-2 text-danger">Chi ha chiesto non ha più la tutela di questo socio: prima di registrare senti chi ce l'ha oggi.</div> @endif
            </li>
        @endforeach
    </ul>
</div>
@endif

@can('impostazioni', \App\Models\RichiestaRecesso::class)
<details class="card mb-4" @if ($errors->recesso->any()) open @endif>
    <summary class="card-header">Dimissioni online: {{ $recessoOnline->attivo ? 'accese' : 'spente' }}</summary>
    <div class="card-body">
        <p class="text-muted">Se le accendi, in fondo al profilo il socio trova «Lascio l'associazione». La richiesta arriva qui e non cambia il suo stato: cambia quando registri la cessazione. Fino ad allora può ritirarla.</p>
        <form method="POST" action="{{ route('cessazioni.recesso.impostazioni') }}">
            @csrf
            @method('PUT')
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="recesso_attivo" name="attivo" value="1" @checked(old('attivo', $recessoOnline->attivo))>
                <label class="form-check-label" for="recesso_attivo">I soci possono chiedere le dimissioni online</label>
            </div>
            <div class="mb-3">
                <label class="form-label" for="recesso_testo">Testo per chi vuole lasciare l'associazione</label>
                <textarea class="form-control @error('testo', 'recesso') is-invalid @enderror" id="recesso_testo" name="testo" rows="4" maxlength="5000">{{ old('testo', $recessoOnline->testo) }}</textarea>
                @error('testo', 'recesso')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text">Scrivi cosa prevede il tuo statuto, anche per la quota in corso.</div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="recesso_regola">Da quando ha effetto</label>
                <textarea class="form-control" id="recesso_regola" name="regola_data" rows="2" maxlength="1000">{{ old('regola_data', $recessoOnline->regola_data) }}</textarea>
                <div class="form-text">La regola del tuo statuto. La legge il socio e la rivedi quando scegli la data.</div>
            </div>
            <button type="submit" class="btn btn-primary">Salva</button>
        </form>
    </div>
</details>
@endcan

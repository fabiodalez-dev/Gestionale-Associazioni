{{-- Dal giorno del turno, per una settimana: chi c'era aggiunge la sua parte. $a: assegnazione --}}
@php
    $restano = \App\Services\VolontariTurni\RelazioneTurno::MASSIMO_FILE - $a->turno->relazione()->count();
    $entro = $a->turno->data->copy()->addDays(\App\Services\VolontariTurni\RelazioneTurno::GIORNI);
@endphp
{{-- Un file rifiutato riporta qui: il testo torna nel turno in cui era stato scritto --}}
@php $ripreso = old('assegnazione') === $a->id; @endphp
<details class="mt-2" @if ($ripreso) open @endif>
    <summary>Racconta com'è andata (entro il {{ $entro->format('d/m/Y') }})</summary>
    @foreach ($a->turno->contributi->where('socio_id', $a->socio_id) as $mio)
        <p class="small text-muted mt-2 mb-0" style="white-space: pre-line;">{{ $mio->testo }}</p>
    @endforeach
    <form method="POST" action="{{ route('area-soci.volontariato.relazione', $a) }}" enctype="multipart/form-data" class="mt-2">
        @csrf
        <input type="hidden" name="assegnazione" value="{{ $a->id }}">
        <div class="mb-3">
            <label class="form-label" for="nota_{{ $a->id }}">La tua parte</label>
            <textarea class="form-control" id="nota_{{ $a->id }}" name="nota" rows="3" maxlength="5000">{{ $ripreso ? old('nota') : '' }}</textarea>
        </div>
        @if ($restano > 0)
            @include('volontari-turni.turni._file-relazione', ['idCampo' => 'file_'.$a->id, 'restano' => $restano])
        @endif
        <button type="submit" class="btn btn-primary">Invia</button>
    </form>
</details>

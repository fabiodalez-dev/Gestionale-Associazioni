{{-- Dal giorno del turno, per una settimana: chi c'era aggiunge la sua parte. $a: assegnazione --}}
@php
    $restano = \App\Services\VolontariTurni\RelazioneTurno::MASSIMO_FILE - $a->turno->relazione()->count();
    $entro = $a->turno->data->copy()->addDays(\App\Services\VolontariTurni\RelazioneTurno::GIORNI);
@endphp
<details class="mt-2">
    <summary>Racconta com'è andata (entro il {{ $entro->format('d/m/Y') }})</summary>
    @if (filled($a->turno->esito_sopralluogo))<p class="small text-muted mt-2 mb-0" style="white-space: pre-line;">{{ $a->turno->esito_sopralluogo }}</p>@endif
    <form method="POST" action="{{ route('area-soci.volontariato.relazione', $a) }}" enctype="multipart/form-data" class="mt-2">
        @csrf
        <div class="mb-3">
            <label class="form-label" for="nota_{{ $a->id }}">La tua parte</label>
            <textarea class="form-control" id="nota_{{ $a->id }}" name="nota" rows="3" maxlength="5000"></textarea>
        </div>
        @if ($restano > 0)
            @include('volontari-turni.turni._file-relazione', ['idCampo' => 'file_'.$a->id, 'restano' => $restano])
        @endif
        <button type="submit" class="btn btn-primary">Invia</button>
    </form>
</details>

{{-- Difficoltà, equipaggiamento e accessibilità dell'uscita: solo le voci scritte, sempre a parole --}}
@php $vociUscita = $evento?->vociSchedaUscita() ?? []; @endphp
@if ($vociUscita !== [])
    <section class="mt-4" aria-labelledby="schedaUscita">
        <h2 class="h5" id="schedaUscita">{{ __('Informazioni sull\'uscita') }}</h2>
        <dl class="row mb-0">
            @foreach ($vociUscita as $etichetta => $testo)
                <dt class="col-sm-4">{{ $etichetta }}</dt>
                <dd class="col-sm-8" style="white-space: pre-line;">{{ $testo }}</dd>
            @endforeach
        </dl>
    </section>
@endif

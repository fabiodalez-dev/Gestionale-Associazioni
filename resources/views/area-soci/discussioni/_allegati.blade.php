@php
    /** @var \App\Models\DiscussioneMessaggio $messaggio */
    /** @var string $rotta nome della rotta che serve l'immagine (area soci o moderazione) */
@endphp
@if ($messaggio->percorsiAllegati() !== [])
    <div class="d-flex flex-wrap gap-2 my-2">
        @foreach ($messaggio->percorsiAllegati() as $indice => $percorso)
            @php $url = route($rotta, ['messaggio' => $messaggio, 'indice' => $indice]); @endphp
            <a href="{{ $url }}" target="_blank" rel="noopener">
                <img src="{{ $url }}" alt="Immagine allegata {{ $indice + 1 }}" class="img-thumbnail" style="max-height: 120px; max-width: 160px; object-fit: cover;" loading="lazy">
            </a>
        @endforeach
    </div>
@endif

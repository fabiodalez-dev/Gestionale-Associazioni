@foreach ($prenotazione->righe as $riga)
    <div class="small">{{ $riga->quantita }} &times; {{ $riga->nome }}: &euro; {{ number_format($riga->quantita * (float) $riga->prezzo, 2, ',', '.') }}</div>
@endforeach

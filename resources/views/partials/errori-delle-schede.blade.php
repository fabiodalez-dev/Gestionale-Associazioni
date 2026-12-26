{{-- Pagine con più moduli, ognuno con i suoi errori: in alto si dice che c'è un errore e dove. Parametro: schede (error bag => [titolo, ancora]) --}}
@foreach ($schede as $nome => [$titolo, $ancora])
    @if ($errors->getBag($nome)->any())
        <div class="alert alert-danger" role="alert"><a href="#{{ $ancora }}" class="alert-link">«{{ $titolo }}» non è stato salvato</a>: {{ $errors->getBag($nome)->first() }}</div>
    @endif
@endforeach

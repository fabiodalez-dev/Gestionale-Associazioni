{{-- Avviso non bloccante nella prima pagina: sparisce dopo la risposta. $daLeggere: elenco di quanti, url e nome del minorenne. --}}
@foreach ($daLeggere as $avviso)
    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span>{{ $avviso['nome'] === null ? __('C\'è qualcosa da leggere e confermare.') : __('C\'è qualcosa da leggere e confermare per :nome.', ['nome' => $avviso['nome']]) }}</span>
        <a href="{{ $avviso['url'] }}" class="btn btn-primary">{{ __('Leggi') }}</a>
    </div>
@endforeach

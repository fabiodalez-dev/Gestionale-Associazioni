{{-- Da includere accanto a un campo con data-dettatura (elenco in DettaturaTest).
     Chi può dettare riceve lo script e il microfono, solo in questa pagina: vedi SecurityHeaders. --}}
@if (($associazioneDettatura = \App\Models\Associazione::query()->find(session('associazione_id'))) && auth()->user()?->can('usaDettatura', $associazioneDettatura))
    @php(request()->attributes->set(\App\Http\Middleware\SecurityHeaders::MICROFONO, true))
    @pushOnce('scripts', 'dettatura')
        <script src="{{ asset('assets/js/dettatura.js') }}" defer></script>
    @endPushOnce
@endif

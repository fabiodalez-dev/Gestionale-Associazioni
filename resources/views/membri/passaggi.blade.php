@extends('membri.pagina')

@section('title', __('Passaggi in auto'))

@section('pagina')
<p>{{ __('Vi mettete d\'accordo fra voi: l\'associazione non organizza il viaggio. Il telefono lo vedono solo chi guida e chi ha un posto in quell\'auto. Tutto si cancella una settimana dopo.') }}</p>
@unless ($puoAgire)<div class="alert alert-info">{{ __('Per chi è minorenne offre e prende i posti chi ne ha la tutela.') }}</div>@endunless
@foreach ($errors->all() as $errore)<div class="alert alert-warning">{{ $errore }}</div>@endforeach

@forelse ($voci as $n => ['voce' => $v, 'righe' => $righe, 'haAuto' => $haAuto])
    <section class="card mb-4" aria-labelledby="voce-{{ $n }}"><div class="card-body">
        <h2 class="h5 text-break" id="voce-{{ $n }}">{{ $v->titolo }}</h2>
        <p class="text-muted">{{ \App\Services\EventiVita\PassaggiAuto::quando($v)->locale(app()->getLocale())->isoFormat('dddd D MMMM, H:mm') }}{{ $v->luogo ? ' · '.$v->luogo : '' }}</p>
        @foreach ($righe as ['passaggio' => $p, 'guido' => $guido, 'mioPosto' => $mioPosto, 'telefono' => $tel, 'va' => $va])
            <div class="border-top py-3">
                <div class="text-break"><strong>{{ $guido ? __('La tua auto') : $p->guida() }}</strong> · {{ __('da') }} {{ $p->partenza }}
                    · <span class="{{ $p->liberi() > 0 ? 'text-success' : 'text-muted' }}">{{ $p->liberi() > 0 ? __('posti liberi: :numero', ['numero' => $p->liberi()]) : __('al completo') }}</span>
                    @if ($p->nota)<br>{{ $p->nota }}@endif</div>
                @unless ($va)<p class="text-danger mb-1">{{ __('Chi guida non risulta più iscritto: cerca un altro passaggio.') }}</p>@endunless
                @if ($guido)
                    <ul class="list-unstyled my-2">
                        @foreach ($p->occupati as $o)
                            <li class="d-flex flex-wrap align-items-center gap-2 mb-1">{{ $o->socio?->nome_completo }} · <a href="tel:{{ preg_replace('/[^0-9+]/', '', $o->telefono) }}">{{ $o->telefono }}</a>
                                <form method="POST" action="{{ $pagina->rotta('passaggi.libera', $o) }}" data-conferma="{{ __('Togliere questa persona dall\'auto? Riceve un\'email.') }}">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-secondary">{{ __('Togli') }}</button></form></li>
                        @endforeach
                    </ul>
                    <form method="POST" action="{{ $pagina->rotta('passaggi.destroy', $p) }}" data-conferma="{{ __('Togliere il passaggio? Chi ha un posto riceve un\'email.') }}">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">{{ __('Non offro più il passaggio') }}</button></form>
                @elseif ($mioPosto)
                    <div class="d-flex flex-wrap align-items-center gap-2 mt-2">{{ __('Hai un posto qui.') }} <a href="tel:{{ preg_replace('/[^0-9+]/', '', $tel) }}">{{ $tel }}</a>
                        <form method="POST" action="{{ $pagina->rotta('passaggi.libera', $mioPosto) }}" data-conferma="{{ __('Lasciare il posto?') }}">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">{{ __('Lascio il posto') }}</button></form></div>
                @elseif ($puoAgire && ! $haAuto && $p->liberi() > 0)
                    <form method="POST" action="{{ $pagina->rotta('passaggi.sali', $p) }}" class="d-flex flex-wrap gap-2 mt-2">
                        @csrf
                        <input type="tel" class="form-control form-control-sm w-auto" name="telefono" maxlength="30" required value="{{ $telefono }}" placeholder="{{ __('Il tuo telefono') }}" aria-label="{{ __('Il tuo telefono') }}">
                        <button type="submit" class="btn btn-sm btn-primary">{{ __('Prendo un posto') }}</button>
                    </form>
                @endif
            </div>
        @endforeach
        @if ($righe->isEmpty())<p>{{ __('Nessuno ha ancora offerto un passaggio.') }}</p>@endif
        @if ($puoAgire && ! $haAuto)
            <details class="border-top pt-3" @if (old('voce') === \App\Services\EventiVita\PassaggiAuto::codice($v)) open @endif>
                <summary>{{ __('Vado in auto e ho posti liberi') }}</summary>
                @php($mia = old('voce') === \App\Services\EventiVita\PassaggiAuto::codice($v))
                <form method="POST" action="{{ $pagina->rotta('passaggi.store') }}" class="row g-2 mt-1">
                    @csrf
                    <input type="hidden" name="voce" value="{{ \App\Services\EventiVita\PassaggiAuto::codice($v) }}">
                    <div class="col-4 col-md-2"><label class="form-label" for="posti-{{ $n }}">{{ __('Posti') }}</label><input type="number" class="form-control" id="posti-{{ $n }}" name="posti" min="1" max="8" required value="{{ $mia ? old('posti') : 3 }}"></div>
                    <div class="col-8 col-md-5"><label class="form-label" for="partenza-{{ $n }}">{{ __('Da dove parti') }}</label><input type="text" class="form-control" id="partenza-{{ $n }}" name="partenza" maxlength="200" required value="{{ $mia ? old('partenza') : '' }}"></div>
                    <div class="col-md-5"><label class="form-label" for="telefono-{{ $n }}">{{ __('Il tuo telefono') }}</label><input type="tel" class="form-control" id="telefono-{{ $n }}" name="telefono" maxlength="30" required value="{{ $mia ? old('telefono') : $telefono }}"></div>
                    <div class="col-12"><label class="form-label" for="nota-{{ $n }}">{{ __('Orario e altre indicazioni (facoltativo)') }}</label><input type="text" class="form-control" id="nota-{{ $n }}" name="nota" maxlength="300" value="{{ $mia ? old('nota') : '' }}"></div>
                    <div class="col-12"><button type="submit" class="btn btn-primary">{{ __('Offri il passaggio') }}</button></div>
                </form>
            </details>
        @endif
    </div></section>
@empty
    <p class="text-muted">{{ __('Quando ti iscrivi a un evento o ricevi una convocazione, qui trovi e offri posti in auto.') }}</p>
@endforelse
@endsection

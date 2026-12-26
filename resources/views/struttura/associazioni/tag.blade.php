@extends('layouts.app')

@section('title', 'Tag delle associazioni')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Tag delle associazioni</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('associazioni.index') }}" class="btn btn-outline-secondary">Torna alle associazioni</a></div>
</div>

<p>Un tag raggruppa più associazioni, per esempio «Sportive» o «Provincia di Padova». Un'associazione può averne più di uno. I tag li vede solo il super admin.</p>
@include('partials.errori-delle-schede', ['schede' => ['nuovo' => ['Nuovo tag', 'nuovo-tag']] + $tag->mapWithKeys(fn ($t): array => [$t->id => [$t->nome, 'tag-'.$t->id]])->all()])

<div class="card mb-4" id="nuovo-tag"><div class="card-body">
    <h2 class="h5">Nuovo tag</h2>
    <form method="POST" action="{{ route('associazioni.tag.store') }}" data-testid="nuovo-tag">
        @csrf
        @include('struttura.associazioni._tag-campi', ['id' => 'nuovo', 'nome' => '', 'scelte' => []])
        <button type="submit" class="btn btn-primary">Crea il tag</button>
    </form>
</div></div>

@foreach ($tag as $t)
    <div class="card mb-4" id="tag-{{ $t->id }}" data-testid="tag-{{ $t->id }}"><div class="card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <h2 class="h5 mb-0 text-break">{{ $t->nome }}</h2>
            <a href="{{ route('associazioni.index', ['tag' => $t->id]) }}" class="small">{{ $t->associazioni->count() === 1 ? '1 associazione' : $t->associazioni->count().' associazioni' }}</a>
        </div>
        @if ($plugin[$t->id] !== [])<p class="small">Plugin assegnati a questo tag: {{ implode(', ', $plugin[$t->id]) }}.</p>@endif
        <form method="POST" action="{{ route('associazioni.tag.update', $t) }}">
            @csrf
            @method('PUT')
            @include('struttura.associazioni._tag-campi', ['id' => $t->id, 'nome' => $t->nome, 'scelte' => $t->associazioni->modelKeys()])
            <button type="submit" class="btn btn-outline-primary">Salva</button>
        </form>
        <form method="POST" action="{{ route('associazioni.tag.destroy', $t) }}" class="mt-2" data-conferma="Eliminare il tag «{{ $t->nome }}»? Le associazioni restano{{ $plugin[$t->id] === [] ? '' : ', ma perdono i plugin assegnati solo a questo tag ('.implode(', ', $plugin[$t->id]).')' }}.">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-sm btn-outline-danger">Elimina il tag</button>
        </form>
    </div></div>
@endforeach
@endsection

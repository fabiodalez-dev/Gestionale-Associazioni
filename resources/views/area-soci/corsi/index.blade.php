@extends('area-soci.layouts.app')

@section('title', 'Corsi - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom"><h1 class="h2"><i class="bi bi-calendar2-check me-2"></i>Corsi</h1></div>
    @if ($corsi->isEmpty() && $mie->isEmpty())<p class="text-muted">Nessun corso aperto.</p>@endif
    @include('_corsi-elenco', ['link' => fn ($corso) => route('area-soci.corsi.show', $corso->id)])
@endsection

@extends('pubblico.layouts.app')

@section('title', __('Convenzioni — ').$associazione->nome)

@section('content')
    <h1 class="h3 mb-3">{{ __('Convenzioni per i soci') }}</h1>
    @if ($convenzioni->isEmpty())<p class="text-muted">{{ __('Al momento non ci sono convenzioni.') }}</p>@else @include('_convenzioni') @endif
@endsection

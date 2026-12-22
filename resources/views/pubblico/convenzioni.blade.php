@extends('pubblico.layouts.app')

@section('title', __('Convenzioni — ').$associazione->nome)

@section('content')
    <h1 class="h3 mb-3">{{ __('Convenzioni per i soci') }}</h1>
    @include('_convenzioni')
@endsection

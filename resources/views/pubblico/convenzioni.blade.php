@extends('pubblico.layouts.app')

@section('title', 'Convenzioni — '.$associazione->nome)

@section('content')
    <h1 class="h3 mb-3">Convenzioni per i soci</h1>
    @include('_convenzioni')
@endsection

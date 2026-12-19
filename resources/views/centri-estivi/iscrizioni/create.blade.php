@extends('layouts.app')

@section('title', 'Nuova iscrizione - '.$centro->nome.' - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2 mb-1"><i class="bi bi-person-plus me-2"></i>Nuova iscrizione</h1>
            <p class="text-muted mb-0">{{ $centro->nome }} {{ $centro->anno }}</p>
        </div>
        <a href="{{ route('centri-estivi.show', $centro) }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>{{ $centro->nome }}</a>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="POST" action="{{ route('centri-estivi.iscrizioni.store', $centro) }}">
                @csrf
                @include('centri-estivi.iscrizioni._form')
                <div class="text-end mt-3">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Iscrivi</button>
                </div>
            </form>
        </div>
    </div>
@endsection

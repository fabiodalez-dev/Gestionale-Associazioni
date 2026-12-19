@extends('layouts.app')

@section('title', 'Modifica '.$centro->nome.' - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-pencil me-2"></i>Modifica centro estivo</h1>
        <a href="{{ route('centri-estivi.show', $centro) }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>{{ $centro->nome }}</a>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="POST" action="{{ route('centri-estivi.update', $centro) }}">
                @csrf
                @method('PUT')
                @include('centri-estivi._form')
                <div class="text-end mt-3">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Salva</button>
                </div>
            </form>
        </div>
    </div>
@endsection

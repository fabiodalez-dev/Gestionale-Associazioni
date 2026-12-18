@extends('layouts.app')

@section('title', 'Modifica istruttore - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-pencil me-2"></i>{{ $istruttore->nome_completo }}</h1>
        <a href="{{ route('istruttori.show', $istruttore) }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Scheda</a>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="POST" action="{{ route('istruttori.update', $istruttore) }}">
                @csrf
                @method('PUT')
                @include('istruttori._form')
                <div class="text-end mt-3">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Salva modifiche</button>
                </div>
            </form>
        </div>
    </div>
@endsection

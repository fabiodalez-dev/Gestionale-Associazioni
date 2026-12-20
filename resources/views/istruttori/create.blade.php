@extends('layouts.app')

@section('title', 'Nuovo istruttore - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-person-plus me-2"></i>Nuovo istruttore</h1>
        <a href="{{ route('istruttori.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Istruttori</a>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="POST" action="{{ route('istruttori.store') }}">
                @csrf
                @include('istruttori._form')
                <div class="text-end mt-3">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Crea istruttore</button>
                </div>
            </form>
        </div>
    </div>
@endsection

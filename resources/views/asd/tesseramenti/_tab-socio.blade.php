{{-- Tab Sport della scheda socio (modalità ASD/SSD, issue #83): tesseramenti sportivi per stagione --}}
@php
    $annoSociale = \App\Services\Tessere\AnnoSociale::per($associazione);
    $tesseramentiSocio = $socio->tesseramentiSportivi()->with('affiliazione')->orderByDesc('stagione')->orderBy('ente_nome')->get();
    $affiliazioniAttive = \App\Models\AffiliazioneSportiva::query()->where('associazione_id', $socio->associazione_id)->where('attiva', true)->orderBy('nome')->get();
    $puoCreare = auth()->user()?->can('create', \App\Models\TesseramentoSportivo::class) ?? false;
    $erroriTesseramento = old('_form') === 'tesseramento_sportivo' && $errors->any();
@endphp

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
    <h5 class="mb-0">Tesseramenti sportivi</h5>
    @if ($puoCreare)
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="collapse" data-bs-target="#nuovo-tesseramento-sportivo"
                aria-expanded="{{ $erroriTesseramento && ! old('_tesseramento_id') ? 'true' : 'false' }}" aria-controls="nuovo-tesseramento-sportivo">
            <i class="bi bi-plus-lg me-1"></i>Nuovo tesseramento
        </button>
    @endif
</div>
<p class="text-muted small">
    Tessere di federazioni ed enti di promozione sportiva.
    @if ($socio->qualifica === \App\Models\Socio::QUALIFICA_TESSERATO)
        Il socio è <strong>solo tesserato</strong>: non compare nel libro soci e non ha diritto di voto in assemblea.
    @endif
</p>

@if ($erroriTesseramento)
    <div class="alert alert-danger py-2" role="alert">
        @foreach ($errors->all() as $messaggio)
            <div>{{ $messaggio }}</div>
        @endforeach
    </div>
@endif

@if ($puoCreare)
    <div class="collapse {{ $erroriTesseramento && ! old('_tesseramento_id') ? 'show' : '' }} mb-4" id="nuovo-tesseramento-sportivo">
        <div class="border rounded p-3">
            @include('asd.tesseramenti._form', [
                'azione' => route('soci.tesseramenti-sportivi.store', $socio),
                'metodo' => 'POST',
                'tesseramento' => null,
                'prefisso' => 'ts-nuovo',
                'etichettaInvio' => 'Aggiungi',
            ])
        </div>
    </div>
@endif

@if ($tesseramentiSocio->isEmpty())
    <p class="text-muted">Nessun tesseramento sportivo registrato.</p>
@else
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead>
                <tr>
                    <th>{{ $annoSociale->stagionale() ? 'Stagione' : 'Anno' }}</th>
                    <th>Ente</th>
                    <th>Numero tessera</th>
                    <th>Disciplina</th>
                    <th>Qualifica</th>
                    <th>Scadenza</th>
                    <th class="text-end">Azioni</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($tesseramentiSocio as $tesseramento)
                    <tr>
                        <td class="text-nowrap">{{ $annoSociale->etichetta((int) $tesseramento->stagione) }}</td>
                        <td>{{ $tesseramento->ente_nome }}</td>
                        <td>{{ $tesseramento->numero_tessera ?? '—' }}</td>
                        <td>{{ $tesseramento->disciplina ?? '—' }}</td>
                        <td>
                            {{ $tesseramento->etichettaQualifica() }}
                            @if ($tesseramento->agonista)
                                <span class="badge bg-light text-dark border ms-1">Agonista</span>
                            @endif
                        </td>
                        <td class="text-nowrap">{{ $tesseramento->data_scadenza?->format('d/m/Y') ?? '—' }}</td>
                        <td class="text-end text-nowrap">
                            @can('update', $tesseramento)
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#tesseramento-{{ $tesseramento->id }}"
                                        aria-expanded="false" aria-controls="tesseramento-{{ $tesseramento->id }}" title="Modifica" aria-label="Modifica il tesseramento {{ $tesseramento->ente_nome }}">
                                    <i class="bi bi-pencil"></i>
                                </button>
                            @endcan
                            @can('delete', $tesseramento)
                                <form method="POST" action="{{ route('soci.tesseramenti-sportivi.destroy', [$socio, $tesseramento]) }}" class="d-inline"
                                      data-conferma="Eliminare il tesseramento {{ $tesseramento->ente_nome }}?">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina" aria-label="Elimina il tesseramento {{ $tesseramento->ente_nome }}"><i class="bi bi-trash"></i></button>
                                </form>
                            @endcan
                        </td>
                    </tr>
                    @can('update', $tesseramento)
                        <tr class="collapse {{ $erroriTesseramento && old('_tesseramento_id') === $tesseramento->id ? 'show' : '' }}" id="tesseramento-{{ $tesseramento->id }}">
                            <td colspan="7" class="bg-body-tertiary">
                                @include('asd.tesseramenti._form', [
                                    'azione' => route('soci.tesseramenti-sportivi.update', [$socio, $tesseramento]),
                                    'metodo' => 'PUT',
                                    'tesseramento' => $tesseramento,
                                    'prefisso' => 'ts-'.$tesseramento->id,
                                    'etichettaInvio' => 'Salva',
                                ])
                            </td>
                        </tr>
                    @endcan
                @endforeach
            </tbody>
        </table>
    </div>
@endif

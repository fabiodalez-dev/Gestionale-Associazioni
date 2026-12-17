{{-- Affiliazioni sportive (modalità ASD/SSD, issue #83): incluso dalla sezione configurazioni "Modalità ASD/SSD" --}}
@if ($associazione->asd()->attiva)
    @php $affiliazioniSportive = \App\Models\AffiliazioneSportiva::query()->where('associazione_id', $associazione->id)->orderBy('nome')->get(); @endphp
    <div class="card mt-4" id="affiliazioni">
        <div class="card-header"><i class="bi bi-diagram-3 me-2"></i>Affiliazioni sportive</div>
        <div class="card-body">
            <p class="text-muted">
                Federazioni, discipline associate ed enti di promozione a cui l'associazione è affiliata.
                Si scelgono quando si registra il tesseramento sportivo di un socio; eliminando un'affiliazione i tesseramenti già registrati tengono il nome dell'ente.
            </p>

            @if ($errors->hasAny(['tipo', 'nome', 'sigla', 'codice_affiliazione']))
                <div class="alert alert-danger py-2" role="alert">
                    @foreach (['tipo', 'nome', 'sigla', 'codice_affiliazione'] as $campoErrore)
                        @error($campoErrore)<div>{{ $message }}</div>@enderror
                    @endforeach
                </div>
            @endif

            @if ($affiliazioniSportive->isNotEmpty())
                <div class="table-responsive mb-4">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Ente</th>
                                <th>Tipo</th>
                                <th>Codice affiliazione</th>
                                <th>Stato</th>
                                <th class="text-end">Azioni</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($affiliazioniSportive as $affiliazione)
                                <tr>
                                    <td class="fw-medium">{{ $affiliazione->etichetta() }}</td>
                                    <td>{{ strtoupper($affiliazione->tipo) === 'ALTRO' ? 'Altro' : strtoupper($affiliazione->tipo) }}</td>
                                    <td>{{ $affiliazione->codice_affiliazione ?? '—' }}</td>
                                    <td>
                                        @if ($affiliazione->attiva)
                                            <span class="badge bg-success">Attiva</span>
                                        @else
                                            <span class="badge bg-secondary">Non attiva</span>
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#affiliazione-{{ $affiliazione->id }}"
                                                aria-expanded="false" aria-controls="affiliazione-{{ $affiliazione->id }}" title="Modifica" aria-label="Modifica {{ $affiliazione->nome }}">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <form method="POST" action="{{ route('configurazioni.asd.affiliazioni.destroy', $affiliazione) }}" class="d-inline"
                                              data-conferma="Eliminare l'affiliazione {{ $affiliazione->nome }}?">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina" aria-label="Elimina {{ $affiliazione->nome }}"><i class="bi bi-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                                <tr class="collapse" id="affiliazione-{{ $affiliazione->id }}">
                                    <td colspan="5" class="bg-body-tertiary">
                                        @include('asd.affiliazioni._form', [
                                            'azione' => route('configurazioni.asd.affiliazioni.update', $affiliazione),
                                            'metodo' => 'PUT',
                                            'affiliazione' => $affiliazione,
                                            'prefisso' => 'aff-'.$affiliazione->id,
                                            'etichettaInvio' => 'Salva',
                                        ])
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <h3 class="h6">Nuova affiliazione</h3>
            @include('asd.affiliazioni._form', [
                'azione' => route('configurazioni.asd.affiliazioni.store'),
                'metodo' => 'POST',
                'affiliazione' => null,
                'prefisso' => 'aff-nuova',
                'etichettaInvio' => 'Aggiungi',
            ])
        </div>
    </div>
@endif

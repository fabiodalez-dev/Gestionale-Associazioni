@extends('area-soci.layouts.app')

@section('title', 'Assemblee - Area Riservata')

@section('content')
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-people me-2"></i>Assemblee</h1>
    </div>

    @if ($assemblee->isEmpty())
        <div class="text-center text-muted py-5">
            <i class="bi bi-people display-5 d-block mb-2"></i>
            Nessuna assemblea convocata al momento.
        </div>
    @endif

    @foreach ($assemblee as $voce)
        @php
            /** @var \App\Models\Riunione $riunione */
            $riunione = $voce['riunione'];
            $partecipante = $voce['partecipante'];
            $delegaData = $voce['delegaData'];
            $aperta = $riunione->stato === 'pianificata' && $riunione->data_ora->gt(\App\Support\OraItaliana::adesso());
            $odg = is_array($riunione->odg) ? $riunione->odg : [];
        @endphp
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span class="fw-semibold">{{ $riunione->titolo }}</span>
                <span class="d-flex align-items-center gap-2">
                    <span class="text-muted small">{{ $riunione->organoLabel() }}</span>
                    @if ($riunione->voto_online || $riunione->partecipazione_remota)
                        <a href="{{ route('area-soci.assemblee.show', $riunione) }}" class="btn btn-sm btn-primary">{{ $riunione->data_ora->gt(\App\Support\OraItaliana::adesso()) ? 'Dettagli' : 'Partecipa e vota' }}</a>
                    @endif
                </span>
            </div>
            <div class="card-body">
                <dl class="row mb-3">
                    <dt class="col-sm-4">Prima convocazione</dt><dd class="col-sm-8">{{ $riunione->data_ora->format('d/m/Y H:i') }}</dd>
                    @if ($riunione->seconda_convocazione_at)
                        <dt class="col-sm-4">Seconda convocazione</dt><dd class="col-sm-8">{{ $riunione->seconda_convocazione_at->format('d/m/Y H:i') }}</dd>
                    @endif
                    <dt class="col-sm-4">Luogo</dt><dd class="col-sm-8">{{ $riunione->luogo ?? $riunione->spazio?->nome ?? 'da definire' }}</dd>
                    <dt class="col-sm-4">Il tuo diritto di voto</dt>
                    <dd class="col-sm-8">{{ $partecipante->avente_diritto_voto ? 'Sì' : 'Partecipi senza diritto di voto' }}</dd>
                </dl>

                @if ($odg !== [])
                    <h6>Ordine del giorno</h6>
                    <ol class="mb-3">
                        @foreach ($odg as $punto)
                            <li>{{ is_array($punto) ? ($punto['punto'] ?? '') : $punto }}</li>
                        @endforeach
                    </ol>
                @endif

                @include('area-soci._assemblea-materiali')

                {{-- Elezioni (issue #9) --}}
                @foreach ($riunione->elezioni as $elezione)
                    @php
                        $mia = $elezione->candidature->firstWhere('socio_id', $socio->id);
                        $candidati = $elezione->candidature->filter->isValida();
                    @endphp
                    <div class="border rounded p-3 mb-3">
                        <div class="d-flex justify-content-between flex-wrap gap-2 mb-2">
                            <h6 class="mb-0">Elezione: {{ $elezione->organoLabel() }}</h6>
                            <span class="small text-muted">{{ $elezione->posti }} posti · candidature dal {{ $elezione->candidature_dal->format('d/m') }} al {{ $elezione->candidature_al->format('d/m/Y') }}</span>
                        </div>
                        @if ($candidati->isNotEmpty())
                            <p class="small mb-2">Candidati: {{ $candidati->map(fn ($c) => $c->socio?->nome_completo ? $c->socio->nome_completo.($c->lista ? ' ('.$c->lista.')' : '') : null)->filter()->join(', ') }}</p>
                        @endif
                        @if ($elezione->stato === 'proclamata')
                            <p class="small mb-0">Eletti: {{ $elezione->candidature->where('eletta', true)->map(fn ($c) => $c->socio?->nome_completo)->join(', ') ?: '—' }}</p>
                        @elseif ($mia && ! $mia->accettata_at && $elezione->stato === 'candidature')
                            <p class="small mb-2">La segreteria ti ha proposto come candidato/a. Accetti?</p>
                            <div class="d-flex gap-2">
                                <form method="POST" action="{{ route('area-soci.elezioni.accetta', $elezione) }}">@csrf<button type="submit" class="btn btn-sm btn-primary">Accetto la candidatura</button></form>
                                <form method="POST" action="{{ route('area-soci.elezioni.ritira', $elezione) }}">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-secondary">Rifiuto</button></form>
                            </div>
                        @elseif ($mia && $elezione->stato === 'candidature')
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <span class="small text-success"><i class="bi bi-check-circle me-1"></i>Sei candidato/a.</span>
                                <form method="POST" action="{{ route('area-soci.elezioni.ritira', $elezione) }}" data-conferma="Ritirare la candidatura?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Ritira la candidatura</button></form>
                            </div>
                        @elseif ($elezione->candidatureAperte())
                            <form method="POST" action="{{ route('area-soci.elezioni.candida', $elezione) }}">
                                @csrf
                                <label class="form-label small" for="pres-{{ $elezione->id }}">Vuoi candidarti? Presentati in poche righe (facoltativo)</label>
                                <textarea name="presentazione" id="pres-{{ $elezione->id }}" class="form-control mb-2" rows="2" maxlength="2000"></textarea>
                                <label class="form-label small" for="lista-{{ $elezione->id }}">Lista (facoltativa)</label>
                                <input type="text" name="lista" id="lista-{{ $elezione->id }}" class="form-control form-control-sm mb-2" maxlength="100">

                                <button type="submit" class="btn btn-sm btn-primary">Mi candido</button>
                            </form>
                        @endif
                    </div>
                @endforeach

                @if ($voce['delegheRicevute']->isNotEmpty())
                    <div class="alert alert-info">
                        <i class="bi bi-person-check me-1"></i>
                        Hai ricevuto la delega di {{ $voce['delegheRicevute']->map(fn ($d) => $d->delegante?->nome_completo)->filter()->join(', ') }}.
                        Ricordati di partecipare: voterai anche a loro nome.
                    </div>
                @endif

                @if ($riunione->ammetteDeleghe() && $partecipante->avente_diritto_voto)
                    <h6 class="mt-3">Non puoi partecipare?</h6>
                    @if ($delegaData)
                        <p class="mb-2">Hai delegato <strong>{{ $delegaData->delegato?->nome_completo }}</strong>. Se partecipi di persona la delega decade e voti tu.</p>
                        @if ($aperta)
                            <form method="POST" action="{{ route('area-soci.assemblee.revoca', $riunione) }}"
                                  data-conferma="Revocare la delega?">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger btn-sm">Revoca la delega</button>
                            </form>
                        @endif
                    @elseif ($aperta && $voce['delegheRicevute']->isEmpty())
                        <p class="text-muted small mb-2">
                            Puoi delegare un altro socio con diritto di voto. Indica il suo numero socio e il cognome.
                            Ogni socio può ricevere al massimo {{ $riunione->max_deleghe_per_socio }} {{ $riunione->max_deleghe_per_socio === 1 ? 'delega' : 'deleghe' }}.
                        </p>
                        <form method="POST" action="{{ route('area-soci.assemblee.delega', $riunione) }}" class="row g-2">
                            @csrf
                            <div class="col-sm-4">
                                <label class="form-label small" for="numero-{{ $riunione->id }}">Numero socio</label>
                                <input type="text" name="numero_socio" id="numero-{{ $riunione->id }}" class="form-control" maxlength="50" required>
                            </div>
                            <div class="col-sm-5">
                                <label class="form-label small" for="cognome-{{ $riunione->id }}">Cognome</label>
                                <input type="text" name="cognome" id="cognome-{{ $riunione->id }}" class="form-control" maxlength="100" required>
                            </div>
                            <div class="col-sm-3 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary w-100">Delega</button>
                            </div>
                        </form>
                    @elseif (! $aperta)
                        <p class="text-muted small mb-0">Le deleghe online sono chiuse: per necessità rivolgiti alla segreteria.</p>
                    @endif
                @endif
            </div>
        </div>
    @endforeach
@endsection

{{-- Copie archiviate di un registro (#384): $archiviati viene da RegistriArchiviati::riquadro() --}}
@if ($archiviati !== null)
@php
    $protocollo = $archiviati['tipo'] === \App\Models\RegistroArchiviato::PROTOCOLLO;
    $puoArchiviare = auth()->user()->can('archivia', [\App\Models\RegistroArchiviato::class, $archiviati['tipo']]);
@endphp
@if ($puoArchiviare || $archiviati['copie']->isNotEmpty())
<div class="card my-4" id="copie-archiviate"><div class="card-body">
    <h2 class="h5">Copie archiviate{{ $protocollo ? ' del '.$archiviati['anno'] : '' }}</h2>
    <p class="text-muted">Un PDF che non cambia più, con un codice che chiunque può verificare. Codice e impronta provano che il file è quello archiviato qui. Non danno una data certa verso terzi: per quella serve una marca temporale o l'invio per PEC.
        @if ($archiviati['tipo'] === \App\Models\RegistroArchiviato::LIBRO_SOCI) La copia contiene tutti i soci e non riporta gli indirizzi.@endif</p>
    @error('registro')<div class="alert alert-danger">{{ $message }}</div>@enderror
    @if ($archiviati['superata'])
        <div class="alert alert-warning">Dopo l'ultima copia il registro del {{ $archiviati['anno'] }} è cambiato.@if ($puoArchiviare) Archiviane una nuova: il codice di quella vecchia risulterà annullato.@endif</div>
    @endif
    @if ($archiviati['copie']->isNotEmpty())
        <ul class="list-unstyled">
            @foreach ($archiviati['copie'] as $parti)
                @php
                    $prima = $parti->first();
                @endphp
                <li class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <span>{{ \App\Support\OraItaliana::di($prima->created_at)?->format('d/m/Y') }}, {{ $prima->righe }} {{ $prima->righe === 1 ? 'riga' : 'righe' }}@if ($prima->autore), {{ trim($prima->autore->nome.' '.$prima->autore->cognome) }}@endif</span>
                    @if ($prima->verifica?->isAnnullato() !== false)<span class="badge bg-secondary">Sostituita</span>@endif
                    @foreach ($parti as $registro)
                        <a href="{{ route('registri-archiviati.show', $registro) }}" class="btn btn-sm btn-outline-secondary">{{ $prima->parti > 1 ? 'Parte '.$registro->parte : 'Scarica' }}</a>
                        @if ($registro->verifica)<a href="{{ route('verifica-documento.show', ['codice' => $registro->verifica->codice_formattato]) }}" class="small" target="_blank" rel="noopener">{{ $registro->verifica->codice_formattato }}</a>@endif
                    @endforeach
                    @can('delete', $prima)
                        <form method="POST" action="{{ route('registri-archiviati.destroy', $prima) }}" data-conferma="Eliminare questa copia? Il file si perde e il codice risulterà annullato.">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>
                    @endcan
                </li>
            @endforeach
        </ul>
    @endif
    @if ($puoArchiviare)
        <form method="POST" action="{{ route('registri-archiviati.store', $archiviati['tipo']) }}">@csrf
            @if ($protocollo)<input type="hidden" name="anno" value="{{ $archiviati['anno'] }}">@endif
            <button type="submit" class="btn btn-outline-primary">{{ $protocollo ? 'Archivia il registro del '.$archiviati['anno'] : 'Archivia la situazione di oggi' }}</button></form>
    @endif
</div></div>
@endif
@endif

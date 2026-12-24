@extends('layouts.app')

@section('title', $m->nome.' - '.session('app_name', config('app.name')))

@section('content')
@php
    use App\Models\ManifestazioneSorte as Sorte;
    $euro = fn (float $v) => number_format($v, 2, ',', '.').' €';
    $puo = auth()->user()?->can('update', $m) ?? false;
    $tombola = $m->tipo === Sorte::TOMBOLA;
    $nomeBiglietti = $tombola ? 'cartelle' : 'biglietti';
    // Le righe scritte più alcune vuote da riempire
    $righe = fn (string $campo) => [...array_values(array_filter((array) old($campo, $m->{$campo} ?? []), 'is_array')), ...array_fill(0, 5, [])];
    $venduti = $m->venduti();
@endphp
<div class="pt-3 pb-2 mb-3 border-bottom">
    <a class="small" href="{{ route('sorte.index') }}"><i class="bi bi-arrow-left me-1"></i>Lotterie, tombole e pesche</a>
    <h1 class="h2">{{ $m->nome }}</h1>
    <p class="text-muted mb-0">{{ Sorte::TIPI[$m->tipo] }}, {{ $m->estrazione_il->format('d/m/Y H:i') }}, {{ $m->comune }}</p>
</div>

@foreach ($m->avvisi() as $avviso)
    <div class="alert alert-{{ $avviso['grave'] ? 'danger' : 'warning' }} py-2" role="alert">{{ $avviso['testo'] }}</div>
@endforeach
<p>
    {{ Sorte::TERRITORIO[$m->tipo] }}
    @if ($tombola)
        I premi possono valere in tutto fino a {{ $euro(Sorte::LIMITI[$m->tipo]) }}.
    @else
        {{ $m->tipo === Sorte::PESCA ? 'Il ricavato' : 'Il valore di tutti i biglietti emessi' }} può arrivare a {{ $euro(Sorte::LIMITI[$m->tipo]) }}. I premi sono solo beni mobili e servizi: niente denaro, titoli, carte di credito o metalli preziosi in lingotti.
    @endif
</p>

<h2 class="h5">Documenti</h2>
<div class="d-flex flex-wrap gap-2 mb-2">
    @foreach (Sorte::DOCUMENTI as $documento => [$nome, $tipi])
        @if (in_array($m->tipo, $tipi, true))<a href="{{ route('sorte.pdf', [$m, $documento]) }}" class="btn btn-outline-secondary"><i class="bi bi-file-earmark-pdf me-1"></i>{{ $nome }}</a>@endif
    @endforeach
</div>
<p class="small text-muted mb-4">Sono modelli da controllare con il Comune e con l'ufficio dei Monopoli (ADM) prima di usarli. ADM pubblica anche un suo schema di comunicazione. @if ($m->tipo !== Sorte::PESCA)Serie e numeri dei {{ $tombola ? 'fogli' : 'biglietti' }} devono essere quelli scritti nella fattura della tipografia.@endif L'estrazione si fa davanti a un incaricato del Sindaco; una copia del verbale va al Prefetto e una all'incaricato.</p>

@if ($m->raccolta)<p>Entrate e spese si tengono nella raccolta fondi <a href="{{ route('raccolte.show', $m->raccolta) }}">{{ $m->raccolta->nome }}</a>.</p>@endif

<form method="POST" action="{{ route('sorte.update', $m) }}" data-altri-moduli="Il registro in fondo ha modifiche non salvate, che andranno perse. Salvare solo dati e premi?">
    @csrf @method('PUT')
    <fieldset @disabled(! $puo)>
        <div class="card mb-3"><div class="card-body row g-2">
            <h2 class="h5">Dati</h2>
            @include('economia.sorte._base')
            <div class="col-12"><label class="form-label" for="finalita">A cosa serve il ricavato</label><input type="text" class="form-control" id="finalita" name="finalita" value="{{ old('finalita', $m->finalita) }}" maxlength="500"></div>
            <div class="col-md-3"><label class="form-label" for="biglietti">Numero di {{ $nomeBiglietti }}</label><input type="number" class="form-control" id="biglietti" name="biglietti" value="{{ old('biglietti', $m->biglietti) }}" min="1"></div>
            <div class="col-md-3"><label class="form-label" for="prezzo">Prezzo (€)</label><input type="number" class="form-control" id="prezzo" name="prezzo" value="{{ old('prezzo', $m->prezzo) }}" min="0.01" step="0.01"></div>
            <div class="col-md-6"><label class="form-label" for="serie">Serie e numerazione</label><input type="text" class="form-control" id="serie" name="serie" value="{{ old('serie', $m->serie) }}" maxlength="100" placeholder="Serie A, dal numero 1 al numero 1000"></div>
            <div class="col-md-6"><label class="form-label" for="esposizione">Dove si vedono i premi</label><input type="text" class="form-control" id="esposizione" name="esposizione" value="{{ old('esposizione', $m->esposizione) }}" maxlength="255"></div>
            <div class="col-md-6"><label class="form-label" for="consegna">Dove e quando si consegnano i premi</label><input type="text" class="form-control" id="consegna" name="consegna" value="{{ old('consegna', $m->consegna) }}" maxlength="255"></div>
            <div class="col-md-3"><label class="form-label" for="monopoli_il">Monopoli: comunicazione ricevuta il</label><input type="date" class="form-control" id="monopoli_il" name="monopoli_il" value="{{ old('monopoli_il', $m->monopoli_il?->toDateString()) }}" aria-describedby="monopoli-aiuto"><div class="form-text" id="monopoli-aiuto">Il giorno in cui l'ufficio l'ha ricevuta.</div></div>
            <div class="col-md-3"><label class="form-label" for="comunicata_il">Prefetto e Sindaco: mandata il</label><input type="date" class="form-control" id="comunicata_il" name="comunicata_il" value="{{ old('comunicata_il', $m->comunicata_il?->toDateString()) }}"></div>
            @if ($tombola)
                <div class="col-md-3"><label class="form-label" for="cauzione_scade_il">La cauzione scade il</label><input type="date" class="form-control" id="cauzione_scade_il" name="cauzione_scade_il" value="{{ old('cauzione_scade_il', $m->cauzione_scade_il?->toDateString()) }}"></div>
                <div class="col-md-3"><label class="form-label" for="premi_consegnati_il">Prova della consegna data il</label><input type="date" class="form-control" id="premi_consegnati_il" name="premi_consegnati_il" value="{{ old('premi_consegnati_il', $m->premi_consegnati_il?->toDateString()) }}" aria-describedby="consegna-aiuto"><div class="form-text" id="consegna-aiuto">All'incaricato del Sindaco entro il {{ $m->consegnareEntro()?->format('d/m/Y') }}, altrimenti il Comune tiene la cauzione.</div></div>
            @endif
            <div class="col-md-6"><label class="form-label" for="raccolta_id">Raccolta fondi</label><select class="form-select" id="raccolta_id" name="raccolta_id"><option value="">Nessuna</option>@foreach ($raccolte as $r)<option value="{{ $r->id }}" @selected(old('raccolta_id', $m->raccolta_id) === $r->id)>{{ $r->nome }} ({{ $r->dal->format('d/m/Y') }})</option>@endforeach</select></div>
        </div></div>

        <div class="card mb-3"><div class="card-body">
            <h2 class="h5">Premi @if (filled($m->premi))<span class="text-muted fw-normal">({{ count($m->premi) }}, valore {{ $euro($m->valorePremi()) }})</span>@endif</h2>
            <p class="small text-muted">Quando salvi compaiono altre righe vuote. Il numero vincente si scrive dopo l'estrazione.</p>
            @foreach ($righe('premi') as $i => $riga)
                <div class="row g-2 mb-2">
                    <div class="col-md-7"><input type="text" class="form-control form-control-sm" name="premi[{{ $i }}][descrizione]" value="{{ $riga['descrizione'] ?? '' }}" maxlength="255" aria-label="Premio {{ $i + 1 }}" placeholder="Premio {{ $i + 1 }}"></div>
                    <div class="col-6 col-md-2"><input type="number" class="form-control form-control-sm" name="premi[{{ $i }}][valore]" value="{{ $riga['valore'] ?? '' }}" min="0" step="0.01" aria-label="Valore del premio {{ $i + 1 }}" placeholder="Valore €"></div>
                    <div class="col-6 col-md-3"><input type="text" class="form-control form-control-sm" name="premi[{{ $i }}][vincente]" value="{{ $riga['vincente'] ?? '' }}" maxlength="50" aria-label="Numero vincente del premio {{ $i + 1 }}" placeholder="Numero vincente"></div>
                </div>
            @endforeach
        </div></div>

        <div class="card mb-3"><div class="card-body row g-2">
            <h2 class="h5">Per il verbale</h2>
            <div class="col-md-3"><label class="form-label" for="invenduti">{{ $tombola ? 'Cartelle invendute' : 'Biglietti invenduti' }}</label><input type="number" class="form-control" id="invenduti" name="invenduti" value="{{ old('invenduti', $m->invenduti) }}" min="0"></div>
            <div class="col-md-5"><label class="form-label" for="incaricato">Incaricato del Sindaco</label><input type="text" class="form-control" id="incaricato" name="incaricato" value="{{ old('incaricato', $m->incaricato) }}" maxlength="200"></div>
        </div></div>
        <input type="hidden" name="fine" value="1">
        @if ($puo)<button type="submit" class="btn btn-primary mb-4">Salva</button>@endif
    </fieldset>
</form>

<form method="POST" action="{{ route('sorte.update', $m) }}" data-altri-moduli="Dati e premi hanno modifiche non salvate, che andranno perse. Salvare solo il registro?">
    @csrf @method('PUT')
    <input type="hidden" name="sezione" value="registro">
    <fieldset @disabled(! $puo)>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h5">Registro {{ $tombola ? 'delle cartelle' : 'dei biglietti' }}</h2>
            <p class="small text-muted">A chi sono andati i blocchetti e quanti ne sono tornati. La serie serve solo se ce n'è più di una. {{ $venduti === null ? '' : "Venduti {$venduti}".($m->prezzo === null ? '.' : ', da incassare '.$euro($venduti * (float) $m->prezzo).'.') }}</p>
            @foreach ($righe('blocchetti') as $i => $riga)
                <div class="row g-2 mb-2">
                    <div class="col-3 col-md-1"><input type="text" class="form-control form-control-sm" name="blocchetti[{{ $i }}][serie]" value="{{ $riga['serie'] ?? '' }}" maxlength="20" aria-label="Blocchetto {{ $i + 1 }}, serie" placeholder="Serie"></div>
                    <div class="col-3 col-md-2"><input type="number" class="form-control form-control-sm" name="blocchetti[{{ $i }}][dal]" value="{{ $riga['dal'] ?? '' }}" min="1" aria-label="Blocchetto {{ $i + 1 }}, primo numero" placeholder="Dal"></div>
                    <div class="col-3 col-md-2"><input type="number" class="form-control form-control-sm" name="blocchetti[{{ $i }}][al]" value="{{ $riga['al'] ?? '' }}" min="1" aria-label="Blocchetto {{ $i + 1 }}, ultimo numero" placeholder="Al"></div>
                    <div class="col-3 col-md-2 order-md-last"><input type="number" class="form-control form-control-sm" name="blocchetti[{{ $i }}][resi]" value="{{ $riga['resi'] ?? '' }}" min="0" aria-label="Blocchetto {{ $i + 1 }}, resi" placeholder="Resi"></div>
                    <div class="col-md-5"><input type="text" class="form-control form-control-sm" name="blocchetti[{{ $i }}][a_chi]" value="{{ $riga['a_chi'] ?? '' }}" maxlength="150" aria-label="Blocchetto {{ $i + 1 }}, consegnato a" placeholder="Consegnato a"></div>
                </div>
            @endforeach
        </div></div>
        <input type="hidden" name="fine" value="1">
        @if ($puo)<button type="submit" class="btn btn-primary mb-4">Salva il registro</button>@endif
    </fieldset>
</form>

@include('allegati._elenco', ['tipo' => 'sorte', 'modello' => $m])
@can('delete', $m)
    <form method="POST" action="{{ route('sorte.destroy', $m) }}" class="mt-4" data-conferma="Eliminare «{{ $m->nome }}»? La raccolta fondi resta.">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger">Elimina</button></form>
@endcan
@endsection

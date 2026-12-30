{{-- Codice da incollare nel sito dell'associazione (#289). Parametri: $associazione --}}
@php
    $daIncorporare = ['eventi' => ['Eventi', 'pubblico.eventi.index'], 'novita' => ['Comunicazioni', 'pubblico.novita'], 'trasparenza' => ['Trasparenza', 'pubblico.trasparenza'], 'iscrizione' => ['Modulo di iscrizione', 'pubblico.iscriviti'],
        'corsi' => ['Corsi', 'pubblico.corsi.index'], 'convenzioni' => ['Convenzioni', 'pubblico.convenzioni'], 'volontariato' => ['Volontariato', 'pubblico.volontariato.index']];
@endphp
<div class="card mb-4" id="incorpora">
    <div class="card-header"><i class="bi bi-window me-2"></i>Mostra le pagine nel tuo sito</div>
    <div class="card-body">
        @if (\App\Support\RitornoSito::origine($associazione) === null)
            <p class="mb-0 text-muted">Scrivi e salva l'indirizzo del sito qui sopra: poi trovi il codice da incollare nelle sue pagine.</p>
        @elseif (! $associazione->frontend_pubblico_attivo)
            <p class="mb-0 text-muted">Le pagine pubbliche sono spente: accendile per poterle mostrare nel tuo sito.</p>
        @elseif (! \App\Support\PaginaIncorporata::protetta())
            <p class="mb-0 text-muted">Per mostrarle solo nel tuo sito serve la «Content Security Policy», ora spenta nelle impostazioni di sistema.</p>
        @else
            <p>Incolla il codice in una pagina di {{ \App\Support\RitornoSito::origine($associazione) }} (in WordPress: blocco «HTML personalizzato»). Funziona solo da quel sito: «www.esempio.it» ed «esempio.it» sono due siti diversi.</p>
            @foreach ($daIncorporare as $chiave => [$nome, $rotta])
                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label mb-0" for="codice_{{ $chiave }}">{{ $nome }}</label>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-copia-da="codice_{{ $chiave }}" data-copia-feedback="Copiato" data-copia-ripristina="2000">Copia</button>
                    </div>
                    <textarea class="form-control form-control-sm font-monospace" id="codice_{{ $chiave }}" rows="3" readonly>{{ \App\Support\PaginaIncorporata::codice($associazione, $chiave, $nome, $rotta) }}</textarea>
                </div>
            @endforeach
            <p class="small text-muted mb-2">Il modulo di iscrizione si compila dentro la pagina solo se sito e gestionale hanno lo stesso dominio, per esempio «www.esempio.it» e «soci.esempio.it». Altrimenti al suo posto c'è un pulsante che lo apre a pagina intera.</p>
            <p class="small text-muted mb-2">Il codice di un modulo online aperto a tutti e quello di una raccolta fondi con la pagina sul sito sono nella loro scheda. Corsi, convenzioni e volontariato mostrano ciò che hai scelto per il sito; se non c'è niente, una frase lo dice.</p>
            <p class="small text-muted mb-0">Donazioni e prenotazioni si aprono sempre a pagina intera, perché i pagamenti non funzionano dentro un'altra pagina. Per le donazioni metti nel sito un link a <code class="text-break">{{ route('pubblico.dona.show', $associazione->slug) }}</code>; aggiungendo <code>?ritorno=</code> e l'indirizzo della pagina, alla fine si torna lì. Vale anche nel codice qui sopra, dopo <code>incorporato=1</code>, con <code>&amp;ritorno=</code>.</p>
        @endif
    </div>
</div>

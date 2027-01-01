{{-- Avviso poco prima che la sessione scada, poi la pagina si chiude da sola: niente dati visibili su un computer incustodito (#475) --}}
@if ($sessione = \App\Support\SessioneScaduta::perLaPagina(request()))
    <dialog class="sessione-dialogo" id="sessione-in-scadenza" aria-labelledby="sessione-titolo" aria-describedby="sessione-testo"
            data-minuti="{{ $sessione['minuti'] }}" data-login="{{ $sessione['login'] }}" data-rinnova="{{ route('sessione.rinnova', $sessione['guardia']) }}"
            data-errore="{{ __('Il sito non risponde: copia quello che hai scritto prima che la pagina si chiuda, poi riprova.') }}">
        <h2 class="h5" id="sessione-titolo">{{ __('Sei ancora qui?') }}</h2>
        <p id="sessione-testo">{{ __('Per sicurezza la sessione si chiude dopo un po\' di inattività. Quello che hai scritto e non salvato andrebbe perso.') }} <span class="text-nowrap">{{ __('Si chiude alle') }} <strong data-ora></strong>.</span></p>
        <p class="text-danger" data-esito role="status"></p>
        <button type="button" class="btn btn-primary" autofocus>{{ __('Resta collegato') }}</button>
    </dialog>
    <script src="{{ asset('assets/js/sessione-inattiva.js') }}" defer></script>
@endif

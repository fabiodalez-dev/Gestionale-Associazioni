{{-- Perché si è tornati qui (App\Support\SessioneScaduta). «scaduta» nell'indirizzo lo mette la pagina che si chiude da sola --}}
@if (session(\App\Support\SessioneScaduta::PAGINA))
    <div class="alert alert-warning mt-3" role="alert">{{ __('La pagina era aperta da troppo tempo e non è stato salvato niente. Ricontrolla i dati e gli allegati, poi invia di nuovo.') }}</div>
@elseif ((session(\App\Support\SessioneScaduta::ACCESSO) || request()->query('scaduta') === '1') && ! $errors->any())
    <div class="alert alert-info mt-3" role="alert">{{ __('La sessione è scaduta per inattività: accedi di nuovo.') }}</div>
@endif

{{-- L'elenco porta già l'esito della coda; nella scheda del socio si cerca --}}
@if ($tessera->email_in_coda_exists ?? $tessera->emailInCoda()->exists())
    <div class="small text-muted">Email in coda</div>
@elseif ($tessera->inviata_il)
    <div class="small text-muted">Inviata il {{ $tessera->inviata_il->timezone('Europe/Rome')->format('d/m/Y') }}</div>
@endif

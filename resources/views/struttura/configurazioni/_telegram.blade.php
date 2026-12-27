@php($tg = $associazione->impostazioni(\App\Settings\TelegramSettings::class))
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-telegram me-2"></i>Canale Telegram</span>
        <span class="badge {{ $tg->attivoEConfigurato() ? 'bg-success' : 'bg-secondary' }}">{{ $tg->attivoEConfigurato() ? 'Attivo' : 'Spento' }}</span>
    </div>
    <div class="card-body">
        <p class="text-muted">Nelle comunicazioni e negli eventi pubblici compare un pulsante per inviarli sul canale dell'associazione. Prima vedi il testo, poi confermi: da solo non parte niente. Quello che è riservato ai soci non si può inviare.</p>
        <details class="mb-4">
            <summary class="fw-medium">Come si configura</summary>
            <ol class="small mt-2 mb-0">
                <li>In Telegram scrivi a <strong>@BotFather</strong>, manda <code>/newbot</code> e segui le istruzioni: alla fine ti dà il token.</li>
                <li>Nel canale apri «Amministratori» e aggiungi il bot, con il permesso di pubblicare messaggi.</li>
                <li>Scrivi qui il nome del canale e il token, salva e premi «Invia messaggio di prova».</li>
            </ol>
        </details>
        <form method="POST" action="{{ route('configurazioni.telegram') }}">
            @csrf
            <div class="form-check form-switch mb-3">
                <input type="hidden" name="attivo" value="0">
                <input class="form-check-input" type="checkbox" role="switch" id="tg_attivo" name="attivo" value="1" @checked(old('attivo', $tg->attivo))>
                <label class="form-check-label" for="tg_attivo">Mostra il pulsante per inviare sul canale</label>
            </div>
            <div class="mb-3">
                <label class="form-label" for="tg_canale">Canale</label>
                <input type="text" class="form-control @error('canale') is-invalid @enderror" id="tg_canale" name="canale" maxlength="40" value="{{ old('canale', $tg->canale) }}" placeholder="@nomecanale" autocomplete="off">
                @error('canale')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="mb-3">
                <label class="form-label" for="tg_token">Token del bot</label>
                <input type="password" class="form-control @error('bot_token') is-invalid @enderror" id="tg_token" name="bot_token" maxlength="130" autocomplete="off" placeholder="{{ $tg->token_cifrato ? 'Salvato' : '' }}">
                @error('bot_token')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text">Viene cifrato e non si può più vedere. Lascia vuoto per tenere quello salvato.</div>
                @if ($tg->token_cifrato)
                    <div class="form-check mt-2">
                        <input class="form-check-input" type="checkbox" id="tg_rimuovi" name="rimuovi_token" value="1">
                        <label class="form-check-label small" for="tg_rimuovi">Rimuovi il token salvato</label>
                    </div>
                @endif
            </div>
            <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Salva</button>
        </form>
        @if ($tg->configurato())
            <hr>
            <form method="POST" action="{{ route('configurazioni.telegram.prova') }}">
                @csrf
                <button type="submit" class="btn btn-outline-secondary"><i class="bi bi-send me-1"></i>Invia messaggio di prova</button>
            </form>
        @endif
    </div>
</div>

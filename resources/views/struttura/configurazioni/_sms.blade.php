@php($sms = $associazione->impostazioni(\App\Settings\SmsSettings::class))
<div class="card"><div class="card-body">
    <p class="text-muted">Servono per mandare via SMS il codice di firma dei documenti. Si usa un account Twilio dell'associazione: ogni SMS si paga a Twilio.</p>
    <form method="POST" action="{{ route('configurazioni.sms') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-5"><label class="form-label" for="account">Account SID</label><input type="text" class="form-control" id="account" name="account" maxlength="34" value="{{ old('account', $sms->account) }}" autocomplete="off"></div>
            <div class="col-md-4"><label class="form-label" for="token">Auth Token</label><input type="password" class="form-control" id="token" name="token" maxlength="100" autocomplete="off" placeholder="{{ $sms->token_cifrato ? 'Salvato' : '' }}"></div>
            <div class="col-md-3"><label class="form-label" for="mittente">Mittente</label><input type="text" class="form-control" id="mittente" name="mittente" maxlength="16" value="{{ old('mittente', $sms->mittente) }}" placeholder="+39…"></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
        </div>
    </form>
</div></div>

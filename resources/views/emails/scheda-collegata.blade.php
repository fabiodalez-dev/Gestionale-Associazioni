<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <title>{{ __('Scheda socio collegata') }}</title>
</head>
<body style="font-family: -apple-system, 'Segoe UI', Roboto, sans-serif; background: #F3F4F6; margin: 0; padding: 24px;">
    <div style="max-width: 520px; margin: 0 auto; background: #ffffff; border-radius: 12px; padding: 32px; border: 1px solid #E5E7EB;">
        <h1 style="font-size: 18px; color: #111827; margin: 0 0 16px;">{{ __('Ciao :nome,', ['nome' => $socio->nome]) }}</h1>
        <p style="font-size: 14px; color: #4B5563; line-height: 1.6;">{{ __('il :quando la tua scheda socio di :associazione è stata collegata all\'accesso di :operatore nel gestionale. Da adesso chi usa quell\'accesso può aprire la tua area soci senza la tua password.', ['quando' => $quando, 'associazione' => $socio->associazione?->nome, 'operatore' => $operatore]) }}</p>
        <p style="font-size: 14px; color: #4B5563; line-height: 1.6;">{{ __('Se l\'hai fatto tu, non devi fare niente. Se non sei stato tu, cambia subito la password dell\'area soci con «Password dimenticata»: così il collegamento non vale più.') }}</p>
        <p style="text-align: center; margin: 28px 0;">
            <a href="{{ route('area-soci.login') }}" style="background: #0D9488; color: #ffffff; text-decoration: none; padding: 12px 28px; border-radius: 8px; font-weight: bold; font-size: 14px; display: inline-block;">{{ __('Vai all\'area soci') }}</a>
        </p>
    </div>
</body>
</html>

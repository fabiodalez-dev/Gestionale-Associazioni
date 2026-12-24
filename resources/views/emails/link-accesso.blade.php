<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <title>{{ __('Entra con il link') }}</title>
</head>
<body style="font-family: -apple-system, 'Segoe UI', Roboto, sans-serif; background: #F3F4F6; margin: 0; padding: 24px;">
    <div style="max-width: 520px; margin: 0 auto; background: #ffffff; border-radius: 12px; padding: 32px; border: 1px solid #E5E7EB;">
        <h1 style="font-size: 18px; color: #111827; margin: 0 0 16px;">{{ __('Ciao :nome,', ['nome' => $persona->nome]) }}</h1>
        <p style="font-size: 14px; color: #4B5563; line-height: 1.6;">{{ __('usa questo pulsante per entrare in :associazione senza password.', ['associazione' => $persona->associazione?->nome]) }}</p>
        <p style="text-align: center; margin: 28px 0;">
            <a href="{{ $url }}" style="background: #0D9488; color: #ffffff; text-decoration: none; padding: 12px 28px; border-radius: 8px; font-weight: bold; font-size: 14px; display: inline-block;">{{ __('Entra') }}</a>
        </p>
        <p style="font-size: 13px; color: #6B7280; line-height: 1.6;">{{ __('Il link vale :minuti minuti e una volta sola. Non inoltrarlo: chi lo apre entra al posto tuo. Se non l\'hai chiesto tu, ignora questa email.', ['minuti' => $minuti]) }}</p>
        <p style="font-size: 12px; color: #9CA3AF; line-height: 1.5; border-top: 1px solid #E5E7EB; padding-top: 16px; margin-top: 24px; word-break: break-all;">{{ $url }}</p>
    </div>
</body>
</html>

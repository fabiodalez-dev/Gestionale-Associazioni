<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Tessera {{ $beneficiario->codice }}</title>
    <style>
        @page { margin: 10px 14px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        .codice { font-size: 20px; font-weight: bold; }
    </style>
</head>
<body>
<table>
    <tr>
        <td style="vertical-align: top;">
            {!! $logoImg !!}
            <p>{{ $associazione->nome }}</p>
            <p class="codice">{{ $beneficiario->codice }}</p>
            <p>Mostra questa tessera al ritiro.</p>
        </td>
        <td style="width: 112px; text-align: right;"><img src="{{ $qr }}" alt="Codice della tessera" style="width: 108px; height: 108px;"></td>
    </tr>
</table>
</body>
</html>

{{-- In cima ai PDF archiviati (#384): l'impronta del file non si può stampare nel file stesso --}}
<table style="width: 100%; border: 1px solid #999; margin: 6px 0 10px; border-collapse: collapse;">
    <tr>
        <td style="border: 0; padding: 6px; width: 70px;"><img src="{{ $archivio['qr'] }}" alt="" style="width: 60px; height: 60px;"></td>
        <td style="border: 0; padding: 6px; font-size: 9px;">
            <strong>Copia archiviata: situazione al {{ $archivio['quando']->format('d/m/Y') }}</strong>@if ($archivio['parti'] > 1), parte {{ $archivio['parte'] }} di {{ $archivio['parti'] }}@endif<br>
            Codice di verifica: <strong>{{ $archivio['codice'] }}</strong><br>
            {{ $archivio['url'] }}<br>
            La pagina di verifica riporta l'impronta SHA-256 di questo file. @if ($nota ?? null){{ $nota }}@endif
        </td>
    </tr>
</table>

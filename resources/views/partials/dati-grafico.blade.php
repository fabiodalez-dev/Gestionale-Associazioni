{{-- I numeri di un grafico in tabella, per chi non lo vede. $titolo, $colonne; $righe: la prima cella è l'intestazione --}}
<details class="mt-2" data-dati-grafico>
    <summary class="small">Mostra i dati in tabella</summary>
    <div class="table-responsive mt-2">
        <table class="table table-sm mb-0" data-no-schede>
            <caption class="caption-top">{{ $titolo }}</caption>
            <thead>
                <tr>@foreach ($colonne as $colonna)<th scope="col" @class(['text-end' => ! $loop->first])>{{ $colonna }}</th>@endforeach</tr>
            </thead>
            <tbody>
                @foreach ($righe as $riga)
                    <tr>
                        @foreach ($riga as $cella)
                            @if ($loop->first)
                                <th scope="row">{{ $cella }}</th>
                            @else
                                <td class="text-end text-nowrap">{{ $cella }}</td>
                            @endif
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</details>

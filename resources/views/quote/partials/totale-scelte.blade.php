{{--
    Totale delle quote scelte: ogni modulo [data-scelta-quote] ha caselle con
    data-importo, un [data-totale] e un pulsante [data-paga]. Senza script il
    pulsante resta attivo e controlla il server.
--}}
@once
    @push('scripts')
        <script @cspNonce>
            document.addEventListener('DOMContentLoaded', function () {
                document.querySelectorAll('[data-scelta-quote]').forEach(function (modulo) {
                    const aggiorna = function () {
                        const scelte = [...modulo.querySelectorAll('input[data-importo]:checked')];
                        const centesimi = scelte.reduce((somma, c) => somma + Number(c.dataset.importo), 0);
                        modulo.querySelector('[data-totale]').textContent = (centesimi / 100).toLocaleString('it-IT', { minimumFractionDigits: 2, useGrouping: false });
                        modulo.querySelector('[data-paga]').disabled = scelte.length < 2;
                    };
                    modulo.addEventListener('change', aggiorna);
                    aggiorna();
                });
            });
        </script>
    @endpush
@endonce

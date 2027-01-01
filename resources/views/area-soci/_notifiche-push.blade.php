{{-- Notifiche push: il permesso va chiesto con un tocco; su iPhone serve l'app sulla schermata Home --}}
<div class="card mb-4"><div class="card-body">
    <h2 class="h5"><i class="bi bi-bell me-2"></i>Notifiche sul telefono</h2>
    <p class="text-muted">Ricevi un avviso per ogni email che ti manda l'associazione. Su iPhone aggiungi prima questa pagina alla schermata Home e aprila da lì. Se cambi la password gli avvisi si disattivano su tutti i dispositivi, così un telefono perso non li riceve più: poi li riattivi da qui.</p>
    <p class="small text-muted">Gli avvisi passano dal servizio del tuo browser o telefono (Google, Apple, Mozilla o Microsoft). Titolo e testo viaggiano cifrati: quel servizio sa che ti arriva un avviso da questo sito, non che cosa c'è scritto.</p>
    <button type="button" class="btn btn-primary" id="push-attiva" data-url="{{ route('area-soci.push.store') }}" data-chiave="{{ app(\App\Services\Comunicazione\NotifichePush::class)->chiavePubblica() }}">Attiva su questo dispositivo</button>
    @if ($dispositiviPush > 0)
        <form method="POST" action="{{ route('area-soci.push.destroy') }}" class="d-inline">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-secondary">Disattiva ovunque ({{ $dispositiviPush }})</button></form>
    @endif
    <p class="small mt-2 mb-0" id="push-esito" role="status"></p>
</div></div>
@push('scripts')
<script @cspNonce>
(function () {
    var bottone = document.getElementById('push-attiva'), esito = document.getElementById('push-esito');
    if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
        bottone.disabled = true;
        esito.textContent = 'Questo browser non riceve notifiche. Su iPhone apri l\'app dalla schermata Home.';
        return;
    }
    function byte(base64) {
        var testo = atob(base64.replace(/-/g, '+').replace(/_/g, '/'));
        return Uint8Array.from(testo, function (c) { return c.charCodeAt(0); });
    }
    bottone.addEventListener('click', async function () {
        try {
            if (await Notification.requestPermission() !== 'granted') {
                esito.textContent = 'Il browser ha bloccato le notifiche: puoi riattivarle dalle impostazioni del sito.';
                return;
            }
            var registrazione = await navigator.serviceWorker.ready;
            var vecchia = await registrazione.pushManager.getSubscription();
            if (vecchia) { await vecchia.unsubscribe(); }
            var nuova = await registrazione.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: byte(bottone.dataset.chiave) });
            var risposta = await fetch(bottone.dataset.url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                body: JSON.stringify(nuova)
            });
            if (!risposta.ok || risposta.redirected) { throw new Error(); }
            esito.textContent = 'Notifiche attive su questo dispositivo.';
        } catch (e) {
            esito.textContent = 'Non riesco ad attivare le notifiche. Riprova tra poco.';
        }
    });
})();
</script>
@endpush

/**
 * Service Worker - Gestione Associazioni PWA (Laravel)
 * Strategie: cache-first per i file statici in /assets, rete per tutto il resto.
 * Le pagine NON vengono mai salvate in cache (contengono dati personali e
 * resterebbero sul dispositivo dopo il logout): senza rete si mostra offline.html.
 * Unica eccezione /checkin (#417): è uguale per tutti e senza dati, e serve ai
 * punti di ritrovo senza segnale. La risposta si salva intera, intestazioni
 * comprese, perché il nonce della CSP è quello degli script nella pagina.
 *
 * Path adattati alla webroot Laravel (public/): URL assoluti dalla root.
 * Bump CACHE_VERSION ad ogni release degli asset.
 */
'use strict';

var CACHE_VERSION = 'v8';
var PAGINA_CHECKIN = '/checkin';
var STATIC_CACHE = 'static-' + CACHE_VERSION;

var PRECACHE_URLS = [
    '/offline.html',
    '/assets/vendor/bootstrap/css/bootstrap.min.css',
    '/assets/vendor/bootstrap/js/bootstrap.bundle.min.js',
    '/assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css',
    '/assets/css/style.css',
    '/assets/css/design-system.css',
    '/assets/css/aspetto.css',
    '/assets/fonts/PublicSansVariable.woff2',
    '/assets/js/main.js',
    '/assets/js/aspetto.js',
    '/assets/js/tabelle-schede.js',
    '/assets/js/lettore-codici.js',
    '/assets/js/coda-checkin.js',
    '/assets/vendor/html5-qrcode/html5-qrcode.min.js',
    '/assets/vendor/bootstrap-icons/font/fonts/bootstrap-icons.woff2?dd67030699838ea613ee6dbda90effa6',
    '/assets/icons/icon.svg',
    '/assets/icons/icon-192.png',
    '/assets/icons/icon-512.png',
    '/manifest.json'
];

// Install: pre-cache static assets
self.addEventListener('install', function(event) {
    event.waitUntil(
        caches.open(STATIC_CACHE).then(function(cache) {
            // Dal server e non dalla cache del browser, o resterebbe il file della versione di prima
            return cache.addAll(PRECACHE_URLS.map(function(url) { return new Request(url, { cache: 'reload' }); }));
        }).then(function() {
            return self.skipWaiting();
        })
    );
});

// Activate: clean old caches
self.addEventListener('activate', function(event) {
    event.waitUntil(
        caches.keys().then(function(cacheNames) {
            return Promise.all(
                cacheNames.filter(function(name) {
                    return name !== STATIC_CACHE;
                }).map(function(name) {
                    return caches.delete(name);
                })
            );
        }).then(function() {
            return self.clients.claim();
        })
    );
});

// Fetch handler
self.addEventListener('fetch', function(event) {
    var request = event.request;
    var url = new URL(request.url);

    // Skip non-GET requests
    if (request.method !== 'GET') return;

    // Skip cross-origin requests (CDN resources handled by browser cache)
    if (url.origin !== self.location.origin) return;

    // Network-only for API endpoints (dati sempre freschi: check-in, verify, ...)
    if (url.pathname.indexOf('/api/') !== -1) return;

    if (request.mode === 'navigate' && url.pathname === PAGINA_CHECKIN) {
        event.respondWith(
            fetch(request).then(function(response) {
                conservaCheckin(response);
                return response;
            }).catch(function() {
                return caches.match(PAGINA_CHECKIN).then(function(pagina) { return pagina || caches.match('/offline.html'); });
            })
        );
        return;
    }

    // Navigazione: sempre dalla rete, offline.html se non c'è connessione (nessuna pagina in cache)
    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(function() {
                return caches.match('/offline.html');
            })
        );
        return;
    }

    // Static assets: cache-first, update in background
    if (isStaticAsset(url.pathname)) {
        event.respondWith(
            caches.match(request).then(function(cached) {
                var fetchPromise = fetch(request).then(function(response) {
                    if (response.ok) {
                        var responseClone = response.clone();
                        caches.open(STATIC_CACHE).then(function(cache) {
                            cache.put(request, responseClone);
                        });
                    }
                    return response;
                }).catch(function() {
                    return cached;
                });

                return cached || fetchPromise;
            })
        );
        return;
    }
});

function conservaCheckin(response) {
    if (!response.ok || response.redirected) return;
    var copia = response.clone();
    return caches.open(STATIC_CACHE).then(function(cache) { return cache.put(PAGINA_CHECKIN, copia); });
}

// Alla prima visita di /checkin il service worker non c'era ancora: la pagina chiede di essere conservata
self.addEventListener('message', function(event) {
    if (event.origin === self.location.origin && event.data === 'conserva-checkin') {
        event.waitUntil(fetch(PAGINA_CHECKIN, { credentials: 'omit' }).then(conservaCheckin).catch(function() {}));
    }
});

function isStaticAsset(pathname) {
    // Solo i file pubblicati dell'app: niente foto, documenti o risposte JSON degli utenti
    return pathname.indexOf('/assets/') === 0 || pathname === '/manifest.json' || pathname === '/offline.html';
}

// Notifiche push dell'area soci (NotifichePush): titolo, testo e pagina da aprire
self.addEventListener('push', function(event) {
    var dati = event.data ? event.data.json() : {};
    event.waitUntil(self.registration.showNotification(dati.titolo || 'Nuovo avviso', {
        body: dati.testo || '',
        icon: '/assets/icons/icon-192.png',
        data: { url: dati.url || '/area-soci' }
    }));
});

self.addEventListener('notificationclick', function(event) {
    event.notification.close();
    // Solo pagine di questo sito: con un altro indirizzo si apre comunque l'area soci
    var url = new URL(event.notification.data.url, self.location.origin);
    event.waitUntil(self.clients.openWindow(url.origin === self.location.origin ? url.href : '/area-soci'));
});

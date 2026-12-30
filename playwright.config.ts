import { defineConfig } from '@playwright/test';

/**
 * Suite E2E del sistema di prenotazione eventi.
 * Avvio: npm run test:e2e (prepara il DB e2e, avvia il server su :8011, esegue i 25 test).
 */
// E2E_PORT / E2E_DB_DATABASE (vedi serve.sh) solo per run locali paralleli.
const PORTA = process.env.E2E_PORT ?? '8011';

export default defineConfig({
    testDir: './tests/e2e/specs',
    globalSetup: './tests/e2e/global-setup.ts',
    timeout: 30_000,
    expect: { timeout: 7_000 },
    // I test condividono il DB seedato: niente parallelismo tra file per evitare
    // interferenze sui posti/prenotazioni (ogni spec usa comunque dati propri).
    fullyParallel: false,
    workers: 1,
    retries: 0,
    reporter: [['list'], ['html', { open: 'never', outputFolder: 'tests/e2e/report' }]],
    use: {
        baseURL: `http://127.0.0.1:${PORTA}`,
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
        locale: 'it-IT',
        // Chromium (headless shell 1223, Playwright 1.60) va in crash se una prova si
        // chiude mentre la pagina installa il service worker: 10 crash su 180 prove,
        // 0 su 180 con il blocco. Lo riaccende solo la 71
        // (check-in senza rete), che aspetta l'installazione prima di chiudersi.
        serviceWorkers: 'block',
    },
    webServer: {
        command: 'bash tests/e2e/serve.sh',
        url: `http://127.0.0.1:${PORTA}/up`,
        reuseExistingServer: false,
        timeout: 30_000,
    },
});

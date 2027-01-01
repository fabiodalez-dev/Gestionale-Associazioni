import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';

/** Toccando una notifica si apre solo questo sito (#510): il service worker gira qui con un browser finto. */
test('la notifica apre la sua pagina solo se è di questo sito', async () => {
    const ascolti: Record<string, (evento: unknown) => void> = {};
    const aperte: string[] = [];
    const self = {
        location: { origin: 'https://soci.example.test' },
        addEventListener: (nome: string, fai: (evento: unknown) => void) => { ascolti[nome] = fai; },
        clients: { openWindow: (url: string) => { aperte.push(url); } },
    };
    runInContext(readFileSync('public/service-worker.js', 'utf8'), createContext({ self, URL }));

    let chiuse = 0;
    for (const url of ['https://soci.example.test/area-soci/quote', '/area-soci', 'https://altrove.example/area-soci', '//altrove.example', 'javascript:alert(1)']) {
        ascolti.notificationclick({ notification: { close: () => chiuse++, data: { url } }, waitUntil: () => undefined });
    }

    expect(chiuse).toBe(5);
    expect(aperte).toEqual(['https://soci.example.test/area-soci/quote', 'https://soci.example.test/area-soci', '/area-soci', '/area-soci', '/area-soci']);
});

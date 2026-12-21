import { test, expect } from '@playwright/test';
import { azzeraThrottle, creaEvento, loginAdmin } from '../helpers';

/**
 * Pulsante "Scatta" (#72): visibile solo su touch (pointer: coarse); la
 * foto scattata finisce nell'input principale, che nella galleria la
 * aggiunge ai file già scelti invece di sostituirli.
 *
 * Throttle azzerato prima di ogni test, come nelle altre spec: il limite
 * del login (5 al minuto per email e IP) conta anche gli accessi riusciti,
 * e la spec 21 che gira subito prima rifà il login admin a ogni test
 * fallito (il worker riparte e rilancia il beforeAll).
 */
test.beforeEach(() => azzeraThrottle());

// PNG 1x1: basta come "foto scattata" per il passaggio di file tra input
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
const foto = (nome: string) => ({ name: nome, mimeType: 'image/png', buffer: PNG });

test.describe('Scatta sul telefono', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true });

    test('galleria evento: la foto scattata si aggiunge a quelle scelte', async ({ page }) => {
        const { evento_id } = creaEvento({ titolo: `Galleria scatta ${Date.now()}` });
        await loginAdmin(page);
        await page.goto(`/eventi/${evento_id}/galleria`);

        const scatta = page.locator('label.scatta-foto');
        await expect(scatta).toBeVisible();

        const principale = page.locator('#galleria-foto');
        await expect(principale).not.toHaveAttribute('capture');
        await principale.setInputFiles([foto('scelta.png')]);

        await page.locator('input[data-scatta-per="galleria-foto"]').setInputFiles([foto('scattata.png')]);

        const nomi = await principale.evaluate((el: HTMLInputElement) => Array.from(el.files ?? []).map((f) => f.name));
        expect(nomi).toEqual(['scelta.png', 'scattata.png']);
    });
});

test.describe('Scatta sul computer', () => {
    test('con il mouse il pulsante non compare', async ({ page }) => {
        const { evento_id } = creaEvento({ titolo: `Galleria desktop ${Date.now()}` });
        await loginAdmin(page);
        await page.goto(`/eventi/${evento_id}/galleria`);

        await expect(page.locator('#galleria-foto')).toBeVisible();
        await expect(page.locator('label.scatta-foto')).toBeHidden();
    });
});

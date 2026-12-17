import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

/**
 * Firma nei moduli pubblici (modalità ASD/SSD, issue #83): lo script del
 * canvas da solo, su una pagina minima (niente server né database).
 *
 * Revisione CodeRabbit di #91: "Cancella" toccato con un secondo dito
 * mentre il primo sta ancora disegnando deve chiudere il tratto. Prima il
 * tratto continuava sul canvas vuoto e al rilascio il campo restava vuoto:
 * firma visibile ma non inviata.
 */
const SCRIPT = readFileSync(join(process.cwd(), 'public/assets/js/firma-canvas.js'), 'utf8');

const PAGINA = `<!DOCTYPE html><html><body>
<div data-firma-modulo>
  <canvas data-firma-canvas style="width:300px;height:150px;display:block"></canvas>
  <input type="hidden" data-firma-valore>
  <button type="button" data-firma-cancella>Cancella</button>
  <span data-firma-stato></span>
</div></body></html>`;

test.describe('Canvas della firma', () => {
    test.beforeEach(async ({ page }) => {
        await page.setContent(PAGINA);
        // Gli eventi sintetici non hanno un puntatore attivo da catturare
        await page.evaluate(() => {
            HTMLCanvasElement.prototype.setPointerCapture = () => {};
        });
        await page.addScriptTag({ content: SCRIPT });
        await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
    });

    const puntatore = (page: import('@playwright/test').Page, tipo: string, x: number, y: number) =>
        page.evaluate(
            ([t, px, py]) => {
                const canvas = document.querySelector('[data-firma-canvas]') as HTMLCanvasElement;
                const r = canvas.getBoundingClientRect();
                canvas.dispatchEvent(new PointerEvent(t as string, { pointerId: 1, button: 0, clientX: r.left + (px as number), clientY: r.top + (py as number), bubbles: true }));
            },
            [tipo, x, y] as const,
        );

    const pixelDisegnati = (page: import('@playwright/test').Page) =>
        page.evaluate(() => {
            const canvas = document.querySelector('[data-firma-canvas]') as HTMLCanvasElement;
            const dati = canvas.getContext('2d')!.getImageData(0, 0, canvas.width, canvas.height).data;
            let n = 0;
            for (let i = 3; i < dati.length; i += 4) {
                if (dati[i] !== 0) n++;
            }
            return n;
        });

    const valore = (page: import('@playwright/test').Page) =>
        page.evaluate(() => (document.querySelector('[data-firma-valore]') as HTMLInputElement).value);

    test('un tratto salva la firma nel campo', async ({ page }) => {
        await puntatore(page, 'pointerdown', 20, 20);
        await puntatore(page, 'pointermove', 120, 80);
        await puntatore(page, 'pointerup', 120, 80);

        expect(await valore(page)).toMatch(/^data:image\/png;base64,/);
        expect(await pixelDisegnati(page)).toBeGreaterThan(0);
    });

    test('Cancella durante un tratto chiude il tratto: niente segni non salvati', async ({ page }) => {
        await puntatore(page, 'pointerdown', 20, 20);
        await puntatore(page, 'pointermove', 60, 40);

        // Secondo dito su "Cancella" mentre il primo è ancora sul canvas
        await page.evaluate(() => (document.querySelector('[data-firma-cancella]') as HTMLButtonElement).click());

        // Il primo dito continua a muoversi e poi si alza
        await puntatore(page, 'pointermove', 140, 100);
        await puntatore(page, 'pointermove', 200, 120);
        await puntatore(page, 'pointerup', 200, 120);

        expect(await valore(page)).toBe('');
        expect(await pixelDisegnati(page)).toBe(0);
    });
});

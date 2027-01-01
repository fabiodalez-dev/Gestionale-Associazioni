import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaEvento, fixture, loginAdmin } from '../helpers';

/** Le pagine di check-in si usano senza mouse, per esempio con un lettore USB (#512). */
test.describe('Check-in da tastiera', () => {
    test.beforeEach(() => azzeraThrottle());

    /** Preme Tab finché l'elemento attivo contiene il testo. */
    async function tabFinoA(page: Page, testo: string): Promise<void> {
        for (let i = 0; i < 120; i++) {
            await page.keyboard.press('Tab');
            if (await page.evaluate((t) => document.activeElement !== document.body && (document.activeElement?.textContent ?? '').includes(t), testo)) return;
        }
        throw new Error(`Con Tab non si arriva a «${testo}»`);
    }

    const anello = (page: Page) => page.evaluate(() => {
        const stile = getComputedStyle(document.activeElement!);
        return [stile.outlineStyle, stile.outlineWidth, stile.outlineColor, stile.boxShadow.includes('rgb(0, 0, 0)')];
    });

    for (const tasto of ['Enter', 'Space']) {
        test(`in /checkin l'evento si sceglie con Tab e ${tasto}`, async ({ page }) => {
            const evento = creaEvento({ titolo: `Tastiera ${tasto} ${Date.now()}`, capienza: 5 });
            await page.goto('/checkin');
            await page.locator('#apiKeyInput').fill(fixture<{ chiave: string }>('crea-chiave-checkin').chiave);
            await page.keyboard.press('Enter');
            const scheda = page.getByRole('button', { name: evento.titolo });
            await expect(scheda).toBeVisible();

            await tabFinoA(page, evento.titolo);
            await expect(scheda).toBeFocused();
            await expect.poll(() => anello(page)).toEqual(['solid', '2px', 'rgb(255, 255, 255)', true]);
            await page.keyboard.press(tasto);
            await expect(page.locator('#screen-checkin')).toBeVisible();
            await expect(page.locator('#checkin-event-name')).toHaveText(evento.titolo);
        });
    }

    test('il contorno si vede anche su pulsanti e campi del chiosco', async ({ page }) => {
        const evento = creaEvento({ titolo: `Chiosco ${Date.now()}`, capienza: 5 });
        await loginAdmin(page);
        await page.goto(`/checkin-kiosk/${evento.evento_id}`);
        await page.locator('#kioskManualeInput').focus();
        await expect.poll(() => anello(page)).toEqual(['solid', '2px', 'rgb(255, 255, 255)', true]);
        await page.keyboard.press('Tab');
        await expect(page.getByRole('button', { name: 'OK', exact: true })).toBeFocused();
        await expect.poll(() => anello(page)).toEqual(['solid', '2px', 'rgb(255, 255, 255)', true]);
    });

    test('il campo del lettore mostra ancora i colori di attesa', async ({ page }) => {
        const evento = creaEvento({ titolo: `Attesa ${Date.now()}`, capienza: 5 });
        await loginAdmin(page);
        await page.goto('/tessere/checkin');
        await page.getByRole('button', { name: evento.titolo }).click();
        const campo = page.locator('#manualInput');
        await campo.pressSequentially('9999', { delay: 120 });
        await page.keyboard.press('Enter');
        await expect(campo).toHaveClass(/lettore-in-attesa/);
        await expect(campo).toHaveCSS('outline-color', 'rgb(255, 193, 7)');

        // E quelli dell'esito, sempre con il focus sul campo
        for (const [esito, colore] of [['ok', 'rgba(25, 135, 84, 0.55)'], ['dup', 'rgba(255, 193, 7, 0.7)'], ['err', 'rgba(220, 53, 69, 0.6)']]) {
            await campo.evaluate((el, classe) => { el.classList.remove('lettore-in-attesa', 'result-ok', 'result-dup', 'result-err'); el.classList.add(classe); (el as HTMLElement).focus(); }, `result-${esito}`);
            await expect.poll(() => campo.evaluate((el) => getComputedStyle(el).boxShadow)).toContain(colore);
        }
    });
});

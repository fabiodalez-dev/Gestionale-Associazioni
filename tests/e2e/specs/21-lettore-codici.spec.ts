import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaEvento, creaSocioConTessera, emailUnica, loginAdmin } from '../helpers';

/**
 * Issue #51 — campo pronto per i lettori di codici USB nella pagina di
 * check-in: un lettore "scrive" il codice in pochi millisecondi e preme
 * Invio, anche più letture una dopo l'altra senza aspettare le risposte.
 */
test.describe('Lettore di codici USB', () => {
    test.beforeEach(() => azzeraThrottle());

    async function apriCheckin(page: Page, titolo: string): Promise<void> {
        await loginAdmin(page);
        await page.goto('/tessere/checkin');
        await page.locator('.event-card', { hasText: titolo }).click();
        // Il campo prende il focus da solo: il lettore scrive lì
        await expect(page.locator('#manualInput')).toBeFocused();
    }

    test('letture rapide in sequenza: tutte registrate, in ordine', async ({ page }) => {
        const evento = creaEvento({ titolo: `Lettore USB ${Date.now()}`, capienza: 50 });
        const soci = [1, 2, 3].map((i) => creaSocioConTessera(emailUnica(`lettore-${i}`)));

        await apriCheckin(page, evento.titolo);

        // Tre letture "da lettore": tasti a 5 ms + Invio, senza attendere le risposte
        for (const socio of soci) {
            await page.keyboard.type(socio.numero_tessera!, { delay: 5 });
            await page.keyboard.press('Enter');
        }

        await expect(page.locator('#checkin-counter')).toHaveText('3', { timeout: 15_000 });
        await expect(page.locator('#recent-list .recent-item')).toHaveCount(3);
        // Il campo è già vuoto e ancora a fuoco per la lettura successiva
        await expect(page.locator('#manualInput')).toHaveValue('');
        await expect(page.locator('#manualInput')).toBeFocused();
    });

    test('digitazione a mano: resta in attesa di conferma', async ({ page }) => {
        const evento = creaEvento({ titolo: `Lettore manuale ${Date.now()}`, capienza: 50 });
        const socio = creaSocioConTessera(emailUnica('lettore-manuale'));

        await apriCheckin(page, evento.titolo);

        await page.keyboard.type(socio.numero_tessera!, { delay: 150 });
        await page.keyboard.press('Enter');

        const campo = page.locator('#manualInput');
        await expect(campo).toHaveAttribute('data-in-attesa', '1');
        await expect(campo).toHaveValue(socio.numero_tessera!);
        await page.waitForTimeout(800);
        await expect(page.locator('#checkin-counter')).toHaveText('0');

        // Conferma con un secondo Invio
        await page.keyboard.press('Enter');
        await expect(page.locator('#checkin-counter')).toHaveText('1', { timeout: 10_000 });
        await expect(campo).toHaveValue('');
    });
});

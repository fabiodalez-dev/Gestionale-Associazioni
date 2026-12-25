import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, configuraPosta, loginAdmin } from '../helpers';

/** Controllo del dominio del mittente nelle impostazioni email. */

async function percorso(page: Page): Promise<void> {
    await loginAdmin(page);
    const riquadro = page.locator('#controlloDominio');
    const pulsante = riquadro.getByRole('button', { name: 'Controlla il dominio' });

    // Mittente Gmail spedito da un altro server: lo dice senza interrogare il DNS
    configuraPosta(false);
    configuraPosta(true, 'associazione@gmail.com');
    await page.goto('/email/impostazioni');
    await pulsante.click();
    const mittente = riquadro.locator('[data-controllo="mittente"]');
    await expect(mittente).toContainText('Da correggere');
    await expect(mittente).toContainText('smtp.example.com');
    await expect(pulsante).toBeEnabled();

    // Dominio .invalid: non esiste, e secondo la rete il DNS dice che manca o non risponde
    configuraPosta(false);
    configuraPosta(true);
    await page.goto('/email/impostazioni');
    await expect(riquadro.locator('[data-controllo]')).toHaveCount(0);
    await riquadro.getByLabel('Selettore DKIM').fill('prova2026');
    await pulsante.click();
    for (const voce of ['spf', 'dkim', 'dmarc']) {
        await expect(riquadro.locator(`[data-controllo="${voce}"]`)).toContainText(/Da correggere|Da migliorare|Non verificabile/, { timeout: 45_000 });
    }

    // L'esito e il selettore restano dopo aver ricaricato
    await page.reload();
    await expect(riquadro.locator('[data-controllo]')).toHaveCount(3);
    await expect(riquadro.getByLabel('Selettore DKIM')).toHaveValue('prova2026');

    // Un selettore sbagliato dà il motivo e il pulsante torna attivo
    await riquadro.getByLabel('Selettore DKIM').fill('non valido');
    await pulsante.click();
    await expect(riquadro.getByText('solo lettere, numeri')).toBeVisible();
    await expect(pulsante).toBeEnabled();

    await riquadro.getByText('Come controllare a mano').click();
    await expect(riquadro.getByText('Mostra originale')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

test.describe('Dominio di posta', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterAll(() => configuraPosta(false));
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page);
    });
});

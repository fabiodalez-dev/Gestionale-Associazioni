import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaSocioConTessera, giornoItaliano, emailUnica, loginAdmin, loginSocio, SOCIO_PASSWORD } from '../helpers';

/** Dimissioni online: richiesta, ritiro, nuova richiesta e registrazione in Cessazioni. */

async function senzaScorrimento(page: Page): Promise<void> {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

async function chiedi(page: Page, motivo: string): Promise<void> {
    await page.locator('#motivo').fill(motivo);
    await page.locator('#password').fill(SOCIO_PASSWORD);
    await page.getByRole('button', { name: 'Chiedi di lasciare l\'associazione' }).click();
    await expect(page.getByRole('heading', { name: 'Richiesta in attesa' })).toBeVisible();
}

async function percorso(page: Page, prefisso: string): Promise<void> {
    page.on('dialog', (finestra) => finestra.accept());
    const email = emailUnica(prefisso);
    creaSocioConTessera(email, { password: SOCIO_PASSWORD });
    const motivo = `${prefisso} ${Date.now()}`;

    // La segreteria accende la funzione e scrive i testi
    await loginAdmin(page);
    await page.goto('/cessazioni');
    await page.locator('summary', { hasText: 'Dimissioni online' }).click();
    await page.locator('#recesso_attivo').check();
    await page.locator('#recesso_testo').fill('La quota già versata resta all\'associazione.');
    await page.locator('#recesso_regola').fill('Dalla fine del mese.');
    await senzaScorrimento(page);
    await page.locator('details button[type="submit"]').click();
    await expect(page.getByText('Impostazioni salvate.')).toBeVisible();

    // Il socio parte dal profilo, chiede, ritira e chiede di nuovo
    await loginSocio(page, email);
    await page.goto('/area-soci/profilo');
    await page.getByRole('link', { name: 'Lascio l\'associazione' }).click();
    await expect(page.getByText('La quota già versata resta all\'associazione.')).toBeVisible();
    await senzaScorrimento(page);
    await chiedi(page, 'Prima richiesta');
    await senzaScorrimento(page);
    await page.getByRole('button', { name: 'Ritira la richiesta' }).click();
    await expect(page.locator('#motivo')).toBeVisible();
    await chiedi(page, motivo);

    // La segreteria trova la finestra già compilata e sceglie la data
    await page.goto('/cessazioni');
    await senzaScorrimento(page);
    await page.locator('li', { hasText: motivo }).getByRole('link', { name: 'Registra la cessazione' }).click();
    const finestra = page.locator('#cessazioneModal');
    await expect(finestra).toBeVisible();
    await expect(finestra.locator('#motivo')).toHaveValue(/Dimissioni chieste online/);
    await expect(finestra.locator('#socio_id')).not.toHaveValue('');
    await finestra.locator('#data').fill(giornoItaliano(0));
    await finestra.locator('button[type="submit"]').click();
    await expect(page.getByText(/Cessazione di .* registrata/)).toBeVisible();
    await expect(page.locator('li', { hasText: motivo })).toHaveCount(0);

    // Da cessato non entra più
    await page.goto('/area-soci/recesso');
    await expect(page).toHaveURL(/area-soci\/login/);
}

test.describe('Dimissioni online', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'recesso'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'recesso-tel');
    });
});

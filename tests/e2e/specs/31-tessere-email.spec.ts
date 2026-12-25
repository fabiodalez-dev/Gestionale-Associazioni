import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, configuraPosta, creaSocioConTessera, emailUnica, loginAdmin } from '../helpers';

/** Tessere per email: dalle tessere scelte, dall'elenco dei soci e dalla scheda del socio. */

async function percorso(page: Page, prefisso: string, telefono = false): Promise<void> {
    const primo = creaSocioConTessera(emailUnica(prefisso));
    const [emailSecondo, emailSenza] = [emailUnica(prefisso), emailUnica(prefisso)];
    const secondo = creaSocioConTessera(emailSecondo);
    const terzo = creaSocioConTessera(emailUnica(prefisso));
    const senzaTessera = creaSocioConTessera(emailSenza, { 'senza-tessera': 1 });
    await loginAdmin(page);
    page.on('dialog', (finestra) => finestra.accept());

    // Elenco delle tessere: la barra compare solo con una scelta
    await page.goto('/tessere');
    const barra = page.locator('#inviaTessereForm');
    await expect(barra).toBeHidden();
    await page.locator(`.tessera-check[value="${primo.tessera_id}"]`).check();
    await expect(barra).toBeVisible();
    await expect(page.locator('#tessereScelte')).toHaveText('1');
    await barra.getByRole('button', { name: 'Invia per email' }).click();
    await expect(page.getByText('1 tessera in coda')).toBeVisible();
    await expect(page.locator('tr', { hasText: primo.numero_tessera! }).getByText('Email in coda')).toBeVisible();

    // Elenco dei soci: l'azione non chiede un valore e dice chi resta fuori.
    // Da telefono l'elenco è a schede, senza caselle per scegliere
    for (const [email, socio, esito] of telefono ? [] : [
        [emailSecondo, secondo, '1 tessera in coda'],
        [emailSenza, senzaTessera, 'nessuna tessera valida'],
    ] as const) {
        // Di partenza l'elenco mostra solo chi ha una tessera attiva
        await page.goto(`/soci?tessera_stato=all&search=${encodeURIComponent(email)}`);
        await page.locator(`.socio-check[value="${socio.socio_id}"]`).check();
        await page.locator('#bulkAzione').selectOption('invia_tessera');
        await expect(page.locator('#bulkValoreBox')).toBeHidden();
        await page.locator('#bulkApplica').click();
        await expect(page.locator('#bulkRiepilogoAzione')).toHaveText('Invia tessera per email');
        await expect(page.locator('#bulkRiepilogoValoreRiga')).toBeHidden();
        await page.locator('#bulkConfermaSubmit').click();
        await expect(page.getByText(esito)).toBeVisible();
    }

    // Scheda del socio: dopo l'invio la tessera risulta in coda e un secondo invio non parte
    await page.goto(`/soci/${terzo.socio_id}`);
    const invia = page.locator(`form[action$="/tessere/${terzo.tessera_id}/invia"] button:visible`).first();
    await invia.click();
    await expect(page.getByText('1 tessera in coda')).toBeVisible();
    await expect(page.getByText('Email in coda').locator('visible=true').first()).toBeVisible();
    await invia.click();
    await expect(page.getByText('già in coda')).toBeVisible();

    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

test.describe('Tessere per email', () => {
    test.describe.configure({ timeout: 60_000 });
    test.beforeAll(() => configuraPosta(true));
    test.afterAll(() => configuraPosta(false));
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'tessera-email'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'tessera-email-tel', true);
    });
});

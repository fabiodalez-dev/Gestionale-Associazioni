import { expect, test, type Page } from '@playwright/test';
import { SLUG, azzeraThrottle, configuraFormIscrizione, creaSocioConTessera, emailUnica, loginAdmin } from '../helpers';

/** Codice fiscale calcolato dai dati, nel pannello e nel modulo pubblico (#211). */

const CF_ROMA = 'RSSMRA85T10H501O';
const CF_MILANO = 'RSSMRA85T10F205R';
const CF_ALTRO = 'BNCNNA90C55F205O';

async function scriviDati(page: Page, prefisso: string): Promise<void> {
    await page.locator(`${prefisso}nome`).fill('Mario');
    await page.locator(`${prefisso}cognome`).fill('Rossi');
    await page.locator(`${prefisso}data_nascita`).fill('1985-12-10');
    await page.locator(`${prefisso}sesso`).selectOption('M');
    await page.locator(`${prefisso}luogo_nascita`).fill('Roma');
    await page.locator(`${prefisso}luogo_nascita`).blur();
}

test.describe('Calcolo del codice fiscale', () => {
    test.beforeEach(() => azzeraThrottle());

    test('nuova iscrizione da computer: il codice si propone, segue i dati e poi resta quello scritto', async ({ page }) => {
        await loginAdmin(page);
        await page.goto('/soci/crea');
        const cf = page.locator('#codice_fiscale');
        const messaggio = page.locator('[data-calcolo-cf-messaggio]');

        await scriviDati(page, '#');
        await expect(cf).toHaveValue(CF_ROMA);
        await expect(messaggio).toContainText('tessera sanitaria');
        // La provincia arriva dal codice proposto
        await expect(page.locator('#provincia_nascita')).toHaveValue('RM');

        // Finché nessuno lo tocca il codice segue i dati, senza inciampare nella provincia di prima
        await page.locator('#luogo_nascita').fill('Milano');
        await page.locator('#luogo_nascita').blur();
        await expect(cf).toHaveValue(CF_MILANO);
        await expect(page.locator('#provincia_nascita')).toHaveValue('MI');

        // Scritto a mano: non si tocca più, c'è solo un avviso
        await cf.fill(CF_ALTRO);
        await cf.blur();
        await expect(messaggio).toContainText('non coincide');
        await page.locator('#nome').fill('Luca');
        await page.locator('#nome').blur();
        await expect(messaggio).toContainText('Nome');
        await expect(cf).toHaveValue(CF_ALTRO);
    });

    test('modifica del socio da telefono: proposta per chi non ha il codice', async ({ page }) => {
        const { socio_id } = creaSocioConTessera(emailUnica('calcolo-cf'));
        await page.setViewportSize({ width: 390, height: 780 });
        await loginAdmin(page);
        await page.goto(`/soci/${socio_id}/modifica`);
        await expect(page.locator('#codice_fiscale')).toHaveValue('');

        await scriviDati(page, '#');
        await expect(page.locator('#codice_fiscale')).toHaveValue(CF_ROMA);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    });

    test.describe('modulo pubblico', () => {
        test.beforeEach(() => configuraFormIscrizione({
            config: JSON.stringify({
                campi_standard: ['codice_fiscale', 'data_nascita', 'sesso', 'luogo_nascita', 'provincia_nascita']
                    .map((campo) => ({ campo, visibile: true, obbligatorio: false })),
            }),
        }));
        test.afterEach(() => configuraFormIscrizione());

        for (const [nome, larghezza] of [['computer', 1280], ['telefono', 390]] as const) {
            test(`da ${nome}: si calcola solo al clic e non sostituisce quello scritto`, async ({ page }) => {
                await page.setViewportSize({ width: larghezza, height: 800 });
                await page.goto(`/a/${SLUG}/iscriviti`);
                const cf = page.locator('#campo-codice_fiscale');
                const calcola = page.getByRole('button', { name: 'Calcola dai dati' });
                const messaggio = page.locator('#messaggio-codice_fiscale');

                await calcola.click();
                await expect(messaggio).toContainText('servono ancora');

                await scriviDati(page, '#campo-');
                await expect(cf).toHaveValue('');
                await calcola.click();
                await expect(cf).toHaveValue(CF_ROMA);
                await expect(messaggio).toContainText('tessera sanitaria');

                // Omonimi: si chiede la provincia
                await cf.fill('');
                await page.locator('#campo-luogo_nascita').fill('Castro');
                await calcola.click();
                await expect(messaggio).toContainText('provincia');
                await expect(cf).toHaveValue('');

                await cf.fill(CF_ALTRO);
                await calcola.click();
                await expect(messaggio).toContainText('non coincide');
                await expect(cf).toHaveValue(CF_ALTRO);
                expect((await calcola.boundingBox())!.height).toBeGreaterThanOrEqual(40);
                expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
            });
        }
    });
});

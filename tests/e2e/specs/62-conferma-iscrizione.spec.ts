import { expect, test } from '@playwright/test';
import { SLUG, azzeraThrottle, configuraFormIscrizione, emailUnica, fixture, loginAdmin, nuovaSessione } from '../helpers';

/**
 * Issue #212: l'associazione sceglie statuto e sito; l'ospite invia il modulo, vede la pagina di conferma, apre il
 * link ricevuto e torna al sito scritto nelle impostazioni.
 */
const SITO = 'https://www.circolo-e2e.example';

test.describe("Conferma dell'iscrizione e ritorno al sito", () => {
    test.beforeEach(() => {
        azzeraThrottle();
        configuraFormIscrizione();
    });

    for (const [nome, viewport] of [['computer', { width: 1280, height: 800 }], ['telefono', { width: 390, height: 844 }]] as const) {
        test(`dal modulo alla conferma, da ${nome}`, async ({ page }) => {
            await page.setViewportSize(viewport);
            await loginAdmin(page);
            await page.goto('/configurazioni?section=moduli');
            await page.locator('#mod_sito').fill(SITO);
            await page.getByRole('button', { name: 'Salva moduli pubblici' }).click();
            await expect(page.locator('#mod_sito')).toHaveValue(SITO);

            await nuovaSessione(page);
            const email = emailUnica(`conferma-${nome}`);
            await page.goto(`/a/${SLUG}/iscriviti?ritorno=${encodeURIComponent(`${SITO}/grazie`)}`);
            await page.locator('#campo-nome').fill('Rita');
            await page.locator('#campo-cognome').fill('Conferma');
            await page.locator('#campo-email').fill(email);
            await page.locator('#campo-telefono').fill('+39 333 1234567');
            await page.locator('#campo-data_nascita').fill('1990-05-10');
            await page.locator('#campo-privacy').check();
            await page.getByRole('button', { name: /invia la richiesta di iscrizione/i }).click();

            await expect(page.getByRole('heading', { name: 'Controlla la tua email' })).toBeVisible();
            await expect(page.getByText(email)).toBeVisible();
            const ritorno = page.getByRole('link', { name: "Torna al sito dell'associazione" });
            await expect(ritorno).toHaveAttribute('href', `${SITO}/grazie`);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
            await page.reload();
            await expect(page.getByText(email)).toHaveCount(0);

            await nuovaSessione(page);
            const { url } = fixture<{ url: string }>('link-conferma-iscrizione', { email });
            await page.goto(url);
            await expect(page.getByRole('heading', { name: 'Email confermata: la richiesta è arrivata' })).toBeVisible();
            await expect(ritorno).toHaveAttribute('href', SITO);

            // Il link vale una volta sola
            await page.goto(url);
            await expect(page.getByRole('heading', { name: 'Questo link non vale più' })).toBeVisible();
        });

        test(`statuto da accettare e PDF nel browser, da ${nome}`, async ({ page }) => {
            await page.setViewportSize(viewport);
            const titolo = `statuto-${nome}-${Date.now()}.pdf`;
            fixture('crea-documento-pubblico', { categoria: 'statuto', titolo });
            await loginAdmin(page);
            await page.goto('/configurazioni?section=moduli');
            await page.locator('#mod_documento_statuto').selectOption({ label: titolo });
            await page.locator('#mod_accetta_statuto').check();
            await page.getByRole('button', { name: 'Salva moduli pubblici' }).click();
            await expect(page.locator('#mod_accetta_statuto')).toBeChecked();

            await nuovaSessione(page);
            await page.goto(`/a/${SLUG}/iscriviti`);
            const casella = page.locator('#consenso_documento_statuto');
            await expect(casella).toHaveAttribute('required', '');
            const link = await page.locator('label[for="consenso_documento_statuto"] a').getAttribute('href');
            const file = await page.request.get(link ?? '');
            expect(file.headers()['content-type']).toBe('application/pdf');
            expect(file.headers()['content-disposition']).toContain('inline');

            await page.locator('#campo-nome').fill('Rita');
            await page.locator('#campo-cognome').fill('Statuto');
            await page.locator('#campo-email').fill(emailUnica(`statuto-${nome}`));
            await page.locator('#campo-telefono').fill('+39 333 1234567');
            await page.locator('#campo-data_nascita').fill('1990-05-10');
            await page.locator('#campo-privacy').check();
            const invia = page.getByRole('button', { name: /invia la richiesta di iscrizione/i });
            await invia.click();
            await expect(page.locator('#consenso_documento_statuto.is-invalid')).toBeVisible();
            await page.locator('#campo-privacy').check();
            await casella.check();
            await invia.click();
            await expect(page.getByRole('heading', { name: 'Controlla la tua email' })).toBeVisible();

            // Le altre prove usano il modulo senza statuto
            await loginAdmin(page);
            await page.goto('/configurazioni?section=moduli');
            await page.locator('#mod_documento_statuto').selectOption('');
            await page.locator('#mod_accetta_statuto').uncheck();
            await page.getByRole('button', { name: 'Salva moduli pubblici' }).click();
            await expect(page.locator('#mod_accetta_statuto')).not.toBeChecked();
        });
    }
});

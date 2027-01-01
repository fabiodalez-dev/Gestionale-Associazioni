import { expect, test } from '@playwright/test';
import { azzeraThrottle, loginAdmin } from '../helpers';

/** Una pagina lasciata aperta avvisa, poi si chiude da sola (#475). */
test.describe('Sessione inattiva', () => {
    test.beforeEach(() => azzeraThrottle());

    test('avviso, «Resta collegato» e poi il login, senza dati a schermo', async ({ page, context }) => {
        await loginAdmin(page);
        await page.clock.install();
        await page.goto('/soci');
        const avviso = page.getByRole('dialog', { name: 'Sei ancora qui?' });
        const minuti = Number(await page.locator('#sessione-in-scadenza').getAttribute('data-minuti'));
        const avanti = (m: number) => page.clock.fastForward(Math.round(m * 60_000));

        await avanti(minuti - 5);
        await expect(avviso).toBeHidden();
        await avanti(4);
        await expect(avviso).toBeVisible();
        await expect(avviso).toContainText(/Si chiude alle \d{2}:\d{2}/);
        await expect(avviso.getByRole('button', { name: 'Resta collegato' })).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(avviso).toBeHidden();
        // Il conto è ripartito
        await avanti(minuti - 5);
        await expect(avviso).toBeHidden();

        // Anche Esc vuol dire che c'è qualcuno
        await avanti(4);
        await expect(avviso).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(avviso).toBeHidden();

        // Nessuno risponde. Il server qui non ha visto passare il tempo: la sessione si toglie a mano
        await context.clearCookies();
        await avanti(minuti + 1);
        await page.waitForURL('**/login?scaduta=1');
        await expect(page.getByText('La sessione è scaduta per inattività: accedi di nuovo.')).toBeVisible();

        // Indietro non rimostra la pagina di prima
        await page.goBack();
        await expect(page).toHaveURL(/\/login/);
    });

    test('chi lavora in un\'altra scheda non viene mandato fuori', async ({ page, context }) => {
        await loginAdmin(page);
        await page.clock.install();
        await page.goto('/soci');
        const minuti = Number(await page.locator('#sessione-in-scadenza').getAttribute('data-minuti'));
        await page.clock.fastForward((minuti - 1) * 60_000);
        const avviso = page.getByRole('dialog', { name: 'Sei ancora qui?' });
        await expect(avviso).toBeVisible();
        // L'altra scheda ha appena parlato con il sito: l'orario lo scrive il server, qui si porta a quello finto della pagina
        const altra = await context.newPage();
        await altra.goto('/login');
        await altra.evaluate((t) => { document.cookie = `sessione_contatto=${t}; path=/`; }, await page.evaluate(() => Date.now()));
        await altra.close();
        await page.clock.fastForward(6_000);
        await expect(avviso).toBeHidden();
    });
});

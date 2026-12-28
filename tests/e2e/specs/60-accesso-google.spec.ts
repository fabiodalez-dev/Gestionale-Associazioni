import { expect, test, type Page } from '@playwright/test';
import { ADMIN, azzeraThrottle, loginAdmin } from '../helpers';

/**
 * Issue #210: accesso con Google. Google non si contatta mai: al suo posto una
 * pagina finta, su un altro sito, rimanda al ritorno. Così si prova nel browser
 * che il cookie di sessione «strict» sopravviva al giro; l'ingresso riuscito e
 * i controlli sul token sono nelle prove PHPUnit.
 */
async function googleFinto(page: Page): Promise<URL[]> {
    const visite: URL[] = [];
    // Playwright non intercetta la destinazione di un reindirizzamento: senza
    // questo passaggio il browser andrebbe davvero su Google
    await page.route(/\/accesso\/google$/, async (rotta) => {
        const risposta = await rotta.fetch({ maxRedirects: 0 });
        const verso = risposta.headers()['location'] ?? '';
        expect(verso).toContain('https://accounts.google.com/');
        await rotta.fulfill({ contentType: 'text/html', body: `<script>location.replace(${JSON.stringify(verso)})</script>` });
    });
    await page.route('https://accounts.google.com/**', async (rotta) => {
        const url = new URL(rotta.request().url());
        visite.push(url);
        const ritorno = new URL(url.searchParams.get('redirect_uri') ?? '');
        ritorno.searchParams.set('error', 'access_denied');
        ritorno.searchParams.set('state', url.searchParams.get('state') ?? '');
        await rotta.fulfill({ contentType: 'text/html', body: `<a href="${ritorno.href.replaceAll('&', '&amp;')}">Torna dal finto Google</a>` });
    });
    return visite;
}

const SCHERMI = { computer: { width: 1280, height: 800 }, telefono: { width: 390, height: 844 } };

test.describe('Accesso con Google', () => {
    test.beforeEach(() => azzeraThrottle());

    for (const [nome, viewport] of Object.entries(SCHERMI)) {
        test(`dal login a Google e ritorno, da ${nome}`, async ({ page }) => {
            await page.setViewportSize(viewport);
            const visite = await googleFinto(page);
            await page.goto('/login');
            const pulsante = page.getByRole('link', { name: 'Accedi con Google' });
            if (nome === 'telefono') expect((await pulsante.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(40);
            await pulsante.click();
            await page.getByRole('link', { name: 'Torna dal finto Google' }).click();

            // «annullato» e non «scaduta»: al ritorno la sessione era quella di partenza
            await expect(page).toHaveURL(/\/login$/);
            await expect(page.getByRole('alert')).toContainText('Accesso con Google annullato');
            expect(visite[0].searchParams.get('hd')).toBe('example.com');
            expect(visite[0].searchParams.get('code_challenge_method')).toBe('S256');
        });

        test(`collegamento dal profilo dopo la password, da ${nome}`, async ({ page }) => {
            await page.setViewportSize(viewport);
            await googleFinto(page);
            await loginAdmin(page);
            await page.goto('/profilo');
            await page.getByRole('link', { name: 'Collega account Google' }).click();
            await page.locator('#password').fill(ADMIN.password);
            await page.getByRole('button', { name: 'Conferma' }).click();
            await page.getByRole('link', { name: 'Torna dal finto Google' }).click();

            await expect(page).toHaveURL(/\/profilo$/);
            await expect(page.getByText('Accesso con Google annullato')).toBeVisible();
            await expect(page.locator('.card', { hasText: 'Accesso con Google' }).getByText('Non collegato')).toBeVisible();
        });
    }
});

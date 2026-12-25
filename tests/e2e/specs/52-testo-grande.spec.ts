import { expect, test, type Page } from '@playwright/test';
import { ACCOUNT_PASSWORD, SLUG, SOCIO_PASSWORD, azzeraThrottle, creaSocioConTessera, emailUnica, fixture, loginAccount, loginAdmin, loginSocio } from '../helpers';

/** Testo grande, contrasto alto e vista semplice; a 390 px nessuna pagina scorre di lato. */

const TELEFONO = { width: 390, height: 844 };

async function scegli(page: Page, ...etichette: string[]): Promise<void> {
    await page.getByRole('button', { name: 'Testo e contrasto' }).click();
    const riquadro = page.locator('[data-aspetto-scelte]');
    for (const etichetta of etichette) {
        await riquadro.getByLabel(etichetta, { exact: true }).check();
    }
    await page.keyboard.press('Escape');
}

const misura = (page: Page): Promise<number> => page.evaluate(() => parseFloat(getComputedStyle(document.documentElement).fontSize));

async function senzaBarra(page: Page, pagine: string[]): Promise<void> {
    for (const pagina of pagine) {
        await page.goto(pagina);
        expect(await misura(page), pagina).toBeCloseTo(20.8, 1);
        await expect(page.getByRole('button', { name: 'Testo e contrasto' }), pagina).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), pagina).toBeLessThanOrEqual(0);
    }
}

async function percorsoStaff(page: Page): Promise<void> {
    await page.goto('/login');
    expect(await misura(page)).toBe(16);
    await scegli(page, 'Molto grande', 'Contrasto alto');
    expect(await misura(page)).toBeCloseTo(20.8, 1);

    // La scelta fatta prima di entrare arriva sul profilo, e da lì su un altro dispositivo
    const salvato = page.waitForResponse((r) => r.url().endsWith('/profilo/aspetto') && r.status() === 204);
    await loginAdmin(page);
    await salvato;
    await page.evaluate(() => localStorage.clear());
    await page.goto('/profilo');
    await expect(page.locator('html')).toHaveAttribute('data-aspetto', 'molto-grande contrasto');

    // La stampa resta com'è
    await page.emulateMedia({ media: 'print' });
    expect(await misura(page)).toBe(16);
    await page.emulateMedia({ media: null });
}

async function tornaNormale(page: Page): Promise<void> {
    await page.goto('/profilo');
    const salvato = page.waitForResponse((r) => r.url().endsWith('/profilo/aspetto') && r.status() === 204);
    await page.getByRole('button', { name: 'Testo e contrasto' }).click();
    await page.locator('[data-aspetto-scelte]').getByLabel('Contrasto alto').uncheck();
    await salvato;
    const ancora = page.waitForResponse((r) => r.url().endsWith('/profilo/aspetto') && r.status() === 204);
    await page.locator('[data-aspetto-scelte]').getByLabel('Normale', { exact: true }).check();
    await ancora;
}

test.beforeEach(() => azzeraThrottle());

test('testo grande da computer: dalla pagina di accesso al profilo', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await percorsoStaff(page);
    await tornaNormale(page);
});

test('testo molto grande a 390 px: pannello', async ({ page }) => {
    test.slow();
    await page.setViewportSize(TELEFONO);
    await percorsoStaff(page);
    try {
        await senzaBarra(page, ['/dashboard', '/soci', '/quote', '/tessere', '/eventi', '/ruoli', '/configurazioni', '/profilo']);
    } finally {
        await tornaNormale(page);
    }
});

test('testo molto grande a 390 px: sito e account', async ({ page }) => {
    await page.setViewportSize(TELEFONO);
    const email = emailUnica('testo-grande');
    fixture('crea-account', { email, password: ACCOUNT_PASSWORD });
    await page.goto(`/a/${SLUG}`);
    await scegli(page, 'Molto grande', 'Link sottolineati');
    await senzaBarra(page, [`/a/${SLUG}`, `/a/${SLUG}/eventi`, `/a/${SLUG}/iscriviti`, `/a/${SLUG}/login`, `/a/${SLUG}/registrati`, '/area-soci/login', '/login']);
    await loginAccount(page, email);
    await senzaBarra(page, [`/a/${SLUG}/account`]);
});

test('vista semplice dell\'area soci a 390 px', async ({ browser }) => {
    const admin = await browser.newPage();
    await loginAdmin(admin);
    const imposta = async (accesa: boolean): Promise<void> => {
        await admin.goto('/configurazioni?section=accesso');
        await admin.getByLabel("Vista semplice dell'area soci").setChecked(accesa);
        await admin.locator('form[action$="/configurazioni/accesso"]').getByRole('button', { name: 'Salva' }).click();
        await expect(admin.getByText('Impostazioni salvate.')).toBeVisible();
    };

    await imposta(true);
    try {
        const email = emailUnica('semplice');
        creaSocioConTessera(email, { password: SOCIO_PASSWORD });
        const page = await browser.newPage({ viewport: TELEFONO });
        await loginSocio(page, email);
        await page.goto('/area-soci');
        const pulsanti = page.locator('.semplice-pulsante');
        await expect(pulsanti).toHaveCount(4);
        await expect(page.locator('.page-container .socio-hero')).toBeHidden();
        await page.locator('.page-container .semplice-altro > summary').click();
        await expect(page.locator('.page-container .socio-hero')).toBeVisible();
        await scegli(page, 'Molto grande');
        await senzaBarra(page, ['/area-soci', '/area-soci/tessere', '/area-soci/quote', '/area-soci/profilo']);
        await page.goto('/area-soci');
        await pulsanti.filter({ hasText: 'La mia tessera' }).click();
        await expect(page).toHaveURL(/\/area-soci\/tessere$/);
        await page.close();
    } finally {
        await imposta(false);
        await admin.close();
    }
});

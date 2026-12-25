import { expect, test, type Browser } from '@playwright/test';
import { azzeraThrottle, emailUnica, fixture, loginAdmin } from '../helpers';

/** Accessi dello staff: doppio fattore chiesto dall'associazione e «Dove sei connesso». */

const PASSWORD = 'TesoriereE2e!2026';

async function percorso(browser: Browser, viewport: { width: number; height: number }, prefisso: string): Promise<void> {
    const admin = await browser.newPage({ viewport });
    await loginAdmin(admin);

    const senzaBarra = async (): Promise<void> => {
        expect(await admin.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    };

    // L'obbligo è spento, con presidente e tesoriere già proposti
    await admin.goto('/ruoli');
    await senzaBarra();
    await expect(admin.getByLabel('Doppio fattore obbligatorio')).not.toBeChecked();
    await expect(admin.locator('#fattore-tesoriere')).toBeChecked();
    await admin.getByLabel('Doppio fattore obbligatorio').check();
    await admin.locator('#sicurezza').getByRole('button', { name: 'Salva' }).click();
    await expect(admin.getByText('Sicurezza degli accessi salvata.')).toBeVisible();

    try {
        // Tempo appena cominciato: lavora e vede la data
        const nuovo = fixture<{ email: string }>('crea-tesoriere', { email: emailUnica(`${prefisso}-nuovo`), password: PASSWORD });
        const conTempo = await browser.newPage({ viewport });
        await loginAdmin(conTempo, nuovo.email, PASSWORD);
        await expect(conTempo.locator('[data-avviso-doppio-fattore]')).toContainText('attivalo entro il');
        await conTempo.close();

        // Tempo finito: solo la pagina per attivarlo
        const scaduto = fixture<{ email: string }>('crea-tesoriere', { email: emailUnica(`${prefisso}-scaduto`), password: PASSWORD, scaduta: 1 });
        const bloccato = await browser.newPage({ viewport });
        await bloccato.goto('/login');
        await bloccato.locator('#email').fill(scaduto.email);
        await bloccato.locator('#password').fill(PASSWORD);
        await bloccato.locator('button.btn-login').click();
        await expect(bloccato).toHaveURL(/\/profilo$/);
        await expect(bloccato.getByText('il tempo per attivarlo è finito')).toBeVisible();
        await bloccato.goto('/soci');
        await expect(bloccato).toHaveURL(/\/profilo$/);
        await bloccato.close();
    } finally {
        await admin.goto('/ruoli');
        await admin.getByLabel('Doppio fattore obbligatorio').uncheck();
        await admin.locator('#sicurezza').getByRole('button', { name: 'Salva' }).click();
        await expect(admin.getByText('Sicurezza degli accessi salvata.')).toBeVisible();
    }

    // Un secondo dispositivo, chiuso a distanza
    const altrove = await browser.newPage({ viewport });
    await loginAdmin(altrove);
    await admin.goto('/profilo');
    await senzaBarra();
    const dispositivi = admin.locator('#dispositivi');
    await expect(dispositivi.getByText('Questo dispositivo')).toBeVisible();
    await dispositivi.getByRole('button', { name: "Chiudi l'accesso da" }).first().click();
    await expect(admin.getByText('Accesso chiuso:')).toBeVisible();

    admin.once('dialog', (dialogo) => dialogo.accept());
    const tutti = dispositivi.getByRole('button', { name: 'Chiudi tutti gli altri' });
    if (await tutti.isVisible()) {
        await tutti.click();
        await expect(admin.getByText('resti connesso solo qui')).toBeVisible();
    }
    await altrove.goto('/dashboard');
    await expect(altrove).toHaveURL(/\/login$/);
    await admin.goto('/dashboard');
    await expect(admin).toHaveURL(/dashboard/);
    await altrove.close();
    await admin.close();
}

test.beforeEach(() => azzeraThrottle());

test('accessi dello staff da computer', async ({ browser }) => {
    await percorso(browser, { width: 1280, height: 800 }, 'accessi-pc');
});

test('accessi dello staff da telefono', async ({ browser }) => {
    await percorso(browser, { width: 390, height: 844 }, 'accessi-tel');
});

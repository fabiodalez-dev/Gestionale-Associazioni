import { expect, test } from '@playwright/test';
import { azzeraThrottle, emailUnica, fixture, loginAdmin } from '../helpers';

/**
 * Issue #220: cambio dell'inizio dell'anno sociale ad anno iniziato. Prima di salvare si vede che cosa comporta, poi si
 * decide per che anno valgono le tessere emesse prima. Ogni prova ha la sua associazione.
 */
const PASSWORD = 'AnnoSociale!2026';

test.describe('Anno sociale con la data di inizio a scelta', () => {
    test.beforeEach(() => azzeraThrottle());

    for (const [nome, viewport, pulsante] of [
        ['computer', { width: 1280, height: 800 }, 'Valevano per il'],
        ['telefono', { width: 390, height: 844 }, 'Valgono anche per il'],
    ] as const) {
        test(`avviso, conferma e scelta «${pulsante}», da ${nome}`, async ({ page }) => {
            await page.setViewportSize(viewport);
            const email = emailUnica(`anno-sociale-${nome}`);
            const { giorno, mese, anno } = fixture<{ giorno: number; mese: number; anno: number }>('crea-associazione-anno-iniziato', { email, password: PASSWORD });
            await loginAdmin(page, email, PASSWORD);

            await page.goto('/configurazioni?section=tesseramento');
            await page.locator('#cfg_scadenza').selectOption('sociale');
            await page.locator('#cfg_inizio_giorno').fill(String(giorno));
            await page.locator('#cfg_inizio_mese').selectOption(String(mese));
            await page.getByRole('button', { name: 'Salva tesseramento' }).click();

            // Niente è salvato finché non si conferma, e l'avviso dice della scelta
            const avviso = page.locator('[data-cambio-anno]');
            await expect(avviso).toContainText('Non è ancora salvato');
            await expect(avviso).toContainText('questi soci non si possono rinnovare');
            await expect(page.locator('[data-emesse-prima]')).toHaveCount(0);
            await page.getByRole('button', { name: 'Ho controllato, salva' }).click();

            const scelta = page.locator(`[data-emesse-prima="${anno}"]`);
            await expect(scelta).toContainText('2 tessere e 2 quote');
            await expect(scelta).toContainText(`${anno}/${anno + 1}`);
            // Uno dei due soci ha anche l'anno scorso: scala pure quello
            const precedenti = `Per un socio passano all'anno prima anche gli anni precedenti, fino al ${anno - 2}/${anno - 1}.`;
            await expect(scelta).toContainText(precedenti);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

            // Annullando la domanda non cambia niente
            const invia = scelta.getByRole('button', { name: pulsante });
            let domanda = '';
            page.once('dialog', (finestra) => {
                domanda = finestra.message();
                return finestra.dismiss();
            });
            await invia.click();
            expect(domanda.includes(precedenti)).toBe(pulsante === 'Valevano per il');
            await expect(scelta).toBeVisible();

            page.once('dialog', (finestra) => finestra.accept());
            await invia.click();
            await expect(scelta).toHaveCount(0);
            if (pulsante === 'Valevano per il') {
                await expect(page.getByText(`Anche gli anni precedenti per un socio, fino al ${anno - 2}/${anno - 1}.`)).toBeVisible();
            }
            await page.reload();
            await expect(page.locator('[data-anni-sociali]')).toBeVisible();
            await expect(scelta).toHaveCount(0);
        });
    }
});

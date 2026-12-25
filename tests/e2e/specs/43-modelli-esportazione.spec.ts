import { readFileSync } from 'node:fs';
import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, emailUnica, fixture, loginAdmin } from '../helpers';

/** Un modello con colonne scelte, riordinate e un valore fisso produce il file dell'elenco dei soci. */

async function percorso(page: Page, prefisso: string): Promise<void> {
    const email = emailUnica(prefisso);
    fixture('crea-socio-con-tessera', { email });
    const nome = `Ente ${email}`;

    await loginAdmin(page);
    await page.goto('/modelli-esportazione');
    await page.getByRole('link', { name: 'Nuovo modello' }).click();
    await page.locator('#nome').fill(nome);
    await page.locator('#formato').selectOption('csv');

    const colonne = page.locator('#colonne > li');
    while ((await colonne.count()) > 0) {
        await colonne.first().getByRole('button', { name: 'Togli la colonna' }).click();
    }
    for (const campo of ['cognome', 'email', 'fisso']) {
        await page.locator('#nuovoCampo').selectOption(campo);
        await page.getByRole('button', { name: 'Aggiungi colonna' }).click();
    }
    await expect(colonne).toHaveCount(3);

    // Il valore fisso si scrive solo dove serve; poi la colonna sale in cima
    await expect(colonne.nth(0).locator('[data-valore]')).toBeHidden();
    await colonne.nth(2).locator('[data-intestazione]').fill('Codice ente');
    await colonne.nth(2).locator('[data-valore]').fill('AB12');
    await colonne.nth(2).getByRole('button', { name: 'Sposta su' }).click();
    await colonne.nth(1).getByRole('button', { name: 'Sposta su' }).click();
    await expect(colonne.nth(0).locator('[data-intestazione]')).toHaveValue('Codice ente');
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    await page.getByRole('button', { name: 'Salva il modello' }).click();
    await expect(page.getByRole('heading', { name: nome })).toBeVisible();

    // Dall'elenco dei soci, con il filtro attivo
    await page.goto(`/soci?search=${encodeURIComponent(email)}`);
    await page.getByRole('button', { name: 'Con modello' }).click();
    const scarica = page.waitForEvent('download');
    await page.locator('[data-modello-esportazione]', { hasText: nome }).click();
    const righe = readFileSync(await (await scarica).path(), 'utf8').trim().split(/\r?\n/);
    expect(righe).toHaveLength(2);
    expect(righe[0]).toContain('"Codice ente"');
    expect(righe[1]).toMatch(/^"AB12".*"E2E"/);
    expect(righe[1]).toContain(email);
}

test.describe('Modelli di esportazione', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'modello-esportazione'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'modello-esportazione-tel');
    });
});

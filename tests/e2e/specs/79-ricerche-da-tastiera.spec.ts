import { expect, test, type Locator, type Page } from '@playwright/test';
import { azzeraThrottle, creaEvento, creaSocioConTessera, emailUnica, loginAdmin } from '../helpers';

/** Ricerca globale e ricerca del socio ai check-in con la tastiera e i lettori di schermo (#514). */
test.describe('Ricerche da tastiera', () => {
    test.beforeEach(() => azzeraThrottle());

    test('ricerca globale: la voce attiva si annuncia e la lista contiene solo risultati', async ({ page }) => {
        const marca = `tastiera${Date.now()}`;
        creaSocioConTessera(`${marca}-a@example.com`);
        creaSocioConTessera(`${marca}-b@example.com`);
        await loginAdmin(page);
        await page.keyboard.press('Control+k');

        const campo = page.getByRole('combobox', { name: 'Cerca', exact: true });
        const lista = page.locator('#globalSearchResults');
        const stato = page.locator('#globalSearchStatus');
        await expect(campo).toBeFocused();
        await expect(campo).toHaveAttribute('aria-expanded', 'false');
        await expect(campo).toHaveAttribute('aria-controls', 'globalSearchResults');
        await expect(stato).toContainText('Digita almeno 2 caratteri');

        await campo.fill(marca);
        const voci = lista.getByRole('group', { name: 'Soci' }).getByRole('option');
        await expect(voci).toHaveCount(2);
        await expect(campo).toHaveAttribute('aria-expanded', 'true');
        await expect(stato).toHaveText('2 risultati');
        // Dentro la lista solo gruppi, e il focus resta nel campo
        expect(await lista.evaluate((l) => [...l.children].every((f) => f.getAttribute('role') === 'group'))).toBe(true);
        await expect(voci.first()).toHaveAttribute('tabindex', '-1');

        const attiva = async (voce: Locator) => {
            await expect(campo).toHaveAttribute('aria-activedescendant', (await voce.getAttribute('id'))!);
            await expect(voce).toHaveAttribute('aria-selected', 'true');
            await expect(campo).toBeFocused();
        };
        await attiva(voci.nth(0));
        await page.keyboard.press('ArrowDown');
        await attiva(voci.nth(1));
        await expect(voci.nth(0)).toHaveAttribute('aria-selected', 'false');
        await page.keyboard.press('ArrowDown');
        await attiva(voci.nth(0));
        await page.keyboard.press('ArrowUp');
        await attiva(voci.nth(1));

        // Senza risultati non resta una voce attiva che non c'è più
        await campo.fill('nessuno-si-chiama-cosi');
        await expect(stato).toContainText('Nessun risultato');
        await expect(stato).toBeVisible();
        await expect(campo).toHaveAttribute('aria-expanded', 'false');
        await expect(campo).not.toHaveAttribute('aria-activedescendant', /.*/);

        await campo.fill(marca);
        await expect(voci).toHaveCount(2);

        // Invio prima che arrivino i risultati nuovi non apre quelli del testo di prima
        const qui = page.url();
        await campo.fill('nessuno-si-chiama-cosi');
        await page.keyboard.press('Enter');
        await expect(stato).toContainText('Nessun risultato');
        expect(page.url()).toBe(qui);

        await campo.fill(marca);
        await expect(voci).toHaveCount(2);
        const indirizzo = await voci.nth(1).getAttribute('href');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Enter');
        await page.waitForURL(indirizzo!);
    });

    /** Dal campo ai suggerimenti e ritorno, con le sole frecce. */
    async function scorri(page: Page, campo: Locator, voci: Locator): Promise<void> {
        await expect(voci).toHaveCount(2);
        await page.keyboard.press('ArrowDown');
        await expect(voci.nth(0)).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('ArrowDown');
        await expect(voci.nth(1)).toBeFocused();
        await page.keyboard.press('ArrowUp');
        await page.keyboard.press('ArrowUp');
        await expect(campo).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Escape');
        await expect(campo).toBeFocused();
        await expect(voci).toHaveCount(0);
    }

    /** Una lettera in più e subito la freccia: la risposta che arriva dopo non toglie il focus e non riapre la lista. */
    async function rispostaTardiva(page: Page, campo: Locator, voci: Locator): Promise<void> {
        await expect(voci).toHaveCount(2);
        let arrivate = 0;
        await page.route(/\/cerca\?/, async (rotta) => { await rotta.continue(); arrivate++; });
        await campo.press('End');
        await page.keyboard.type('x');
        await page.keyboard.press('ArrowDown');
        await page.waitForTimeout(700);
        await expect(voci.nth(0)).toBeFocused();
        await page.keyboard.press('Escape');
        await page.waitForTimeout(700);
        await expect(voci).toHaveCount(0);
        await expect(campo).toBeFocused();
        expect(arrivate).toBe(0);
        await page.unroute(/\/cerca\?/);
    }

    test('check-in: i soci trovati si scorrono con le frecce e Invio nel campo resta quello del lettore', async ({ page }) => {
        const marca = `frecce${Date.now()}`;
        creaSocioConTessera(`${marca}-a@example.com`);
        creaSocioConTessera(`${marca}-b@example.com`);
        const evento = creaEvento({ titolo: `Frecce ${Date.now()}`, capienza: 9 });
        await loginAdmin(page);
        await page.goto('/tessere/checkin');
        await page.getByRole('button', { name: evento.titolo }).click();

        const campo = page.locator('#manualInput');
        const gruppo = page.getByRole('group', { name: 'Soci trovati' });
        const voci = gruppo.getByRole('button');
        await campo.fill(marca);
        await expect(page.locator('.ricerca-soci-checkin [role="status"]')).toHaveText('2 soci trovati.');
        await scorri(page, campo, voci);
        await campo.fill('');
        await campo.fill(marca);
        await rispostaTardiva(page, campo, voci);

        // Invio nel campo non sceglie un socio: il testo scritto a mano aspetta conferma, come prima
        await campo.fill('');
        await campo.pressSequentially(marca, { delay: 60 });
        await expect(voci).toHaveCount(2);
        await page.keyboard.press('Enter');
        await expect(campo).toHaveAttribute('data-in-attesa', '1');
        await expect(voci).toHaveCount(0);

        await campo.fill('');
        await campo.fill(marca);
        await expect(voci).toHaveCount(2);
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Enter');
        await expect(page.getByRole('button', { name: 'Conferma', exact: true })).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(page.locator('#result-overlay')).toContainText('Socio E2E');
    });

    test('chiosco delle presenze: dopo la scelta si continua da «Registra ingresso»', async ({ page }) => {
        const marca = `chiosco${Date.now()}`;
        creaSocioConTessera(`${marca}-a@example.com`);
        creaSocioConTessera(`${marca}-b@example.com`);
        await loginAdmin(page);
        await page.goto('/presenze-sede/kiosk');
        const sede = page.locator('.sede-scelta button').first();
        if (await sede.isVisible()) await sede.click();

        await page.getByRole('tab', { name: 'Cerca per nome' }).click();
        const campo = page.locator('#cercaSocio');
        const voci = page.getByRole('group', { name: 'Soci trovati' }).getByRole('button');
        await campo.fill(marca);
        await expect(page.locator('#statoRicerca')).toHaveText('2 soci trovati.');
        await scorri(page, campo, voci);
        await campo.fill('');
        await campo.fill(marca);
        await rispostaTardiva(page, campo, voci);

        await campo.fill(`${marca}-a`);
        await expect(voci).toHaveCount(1);
        await expect(page.locator('#statoRicerca')).toHaveText('1 socio trovato.');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Enter');
        await expect(page.getByRole('button', { name: 'Registra ingresso' })).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(page.locator('#kioskResult')).toContainText('Ingresso registrato');
        // Pronti per il prossimo, senza cercare il campo
        await expect(campo).toBeFocused();
        await expect(campo).toHaveValue('');
    });

    test('chiosco delle presenze: con il file di prima ancora in cache la ricerca funziona', async ({ page }) => {
        const marca = `vecchio${Date.now()}`;
        creaSocioConTessera(`${marca}@example.com`);
        await page.addInitScript(() => Object.defineProperty(window, 'RicercaSociCheckin', { value: { collega: () => null }, writable: false }));
        await loginAdmin(page);
        await page.goto('/presenze-sede/kiosk');
        const sede = page.locator('.sede-scelta button').first();
        if (await sede.isVisible()) await sede.click();
        await page.getByRole('tab', { name: 'Cerca per nome' }).click();
        await page.locator('#cercaSocio').fill(marca);
        await page.locator('#risultatiRicerca button').first().click();
        await expect(page.getByRole('button', { name: 'Registra ingresso' })).toBeFocused();
    });
});

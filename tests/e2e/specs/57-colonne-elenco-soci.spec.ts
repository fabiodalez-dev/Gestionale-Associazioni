import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, emailUnica, fixture, loginAdmin } from '../helpers';

/** Colonne da scegliere e ordinamento nell'elenco soci (#207). */

function creaSoci(prefisso: string): void {
    for (const n of [1, 2]) {
        fixture('crea-socio-con-tessera', { email: emailUnica(`${prefisso}-${n}`) });
    }
}

async function scegliColonne(page: Page, azione: 'Applica' | 'Ripristina', colonne: string[] = []): Promise<void> {
    await page.getByRole('button', { name: 'Colonne' }).click();
    const pannello = page.locator('form[action$="/soci/colonne"]');
    for (const colonna of colonne) {
        await pannello.getByLabel(colonna, { exact: true }).check();
    }
    await pannello.getByRole('button', { name: azione }).click();
}

test.describe('Colonne e ordine dell\'elenco soci', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer: colonne, ordine, filtri e azioni in blocco', async ({ page }) => {
        creaSoci('colonne');
        await loginAdmin(page);
        await page.goto('/soci');
        const numero = page.getByRole('columnheader', { name: 'Numero socio' });
        await expect(numero).toHaveCount(0);

        await scegliColonne(page, 'Applica', ['Numero socio', 'Città']);
        await expect(numero).toBeVisible();

        await numero.getByRole('button').click();
        await expect(numero).toHaveAttribute('aria-sort', 'ascending');
        const posizione = await numero.evaluate((th) => (th as HTMLTableCellElement).cellIndex + 1);
        const numeri = async (): Promise<number[]> =>
            (await page.locator(`#sociResults tbody td:nth-child(${posizione})`).allTextContents()).map((t) => t.trim()).filter((t) => /^\d+$/.test(t)).map(Number);
        const crescenti = await numeri();
        expect(crescenti.length).toBeGreaterThan(1);
        expect(crescenti).toEqual([...crescenti].sort((a, b) => a - b));

        await numero.getByRole('button').click();
        await expect(numero).toHaveAttribute('aria-sort', 'descending');

        // Un filtro non fa perdere né l'ordine né le colonne
        await page.locator('#tessera_stato').selectOption('all');
        await expect(page).toHaveURL(/tessera_stato=all/);
        await expect(numero).toHaveAttribute('aria-sort', 'descending');
        const decrescenti = await numeri();
        expect(decrescenti).toEqual([...decrescenti].sort((a, b) => b - a));

        // Le azioni in blocco vedono ancora le righe
        await page.locator('.socio-check').first().check();
        await expect(page.locator('#bulkCount')).toHaveText('1');

        // La ricerca aggiorna l'elenco senza ricaricare la pagina: il cursore resta dov'è
        await page.evaluate(() => document.body.setAttribute('data-stessa-pagina', ''));
        await page.locator('#search').pressSequentially('nessuno si chiama così');
        await expect(page.locator('#sociCount')).toHaveText('0 soci trovati');
        await expect(page.locator('#search')).toBeFocused();
        await expect(page.locator('body[data-stessa-pagina]')).toHaveCount(1);
        await expect(page.locator('#bulkBar')).toBeHidden();

        // Tornando sull'elenco la scelta c'è ancora, poi si ripristina
        await page.goto('/soci');
        await expect(numero).toHaveAttribute('aria-sort', 'descending');
        await scegliColonne(page, 'Ripristina');
        await expect(page.getByRole('columnheader', { name: 'Tessera' })).toBeVisible();
        await expect(numero).toHaveCount(0);
    });

    test('da computer: dopo una ricerca schede e «Salva filtri» usano i filtri in uso', async ({ page }) => {
        creaSoci('filtri');
        await loginAdmin(page);
        await page.goto('/soci');
        await page.locator('#search').fill('E2E');
        await expect(page).toHaveURL(/search=E2E/);
        await page.getByRole('button', { name: 'Filtri avanzati' }).click();
        await page.locator('#has_tessera').selectOption('yes');
        await expect(page.locator('#avanzatiAttivi')).toHaveText('1');
        await page.locator('#status').selectOption('Attivo');
        await expect(page.locator('[data-stato="Attivo"]')).toHaveClass(/active/);
        await expect(page.locator('[data-stato="all"]')).not.toHaveClass(/active/);

        // La scheda aggiornata apre la pagina, non i dati della ricerca
        await page.locator('[data-stato="all"]').click();
        await expect(page).not.toHaveURL(/ajax=/);
        await expect(page.locator('#status')).toHaveValue('all');
        await expect(page.locator('#search')).toHaveValue('E2E');
        await page.locator('[data-stato="Attivo"]').click();
        await expect(page.locator('#status')).toHaveValue('Attivo');
        // Il numero sulla scheda conta con e senza tessera: quel filtro si azzera (#372)
        await expect(page.locator('#has_tessera')).toHaveValue('all');
        // Con uno stato scelto i filtri avanzati sono già aperti
        await expect(page.locator('#filtriAvanzati')).toHaveClass(/\bshow\b/);
        await page.locator('#has_tessera').selectOption('yes');
        await expect(page.locator('#avanzatiAttivi')).toHaveText('1');

        const nome = `Filtri in uso ${Date.now()}`;
        await page.getByPlaceholder('Nome preset').fill(nome);
        await page.getByRole('button', { name: 'Salva filtri' }).click();
        // Dopo il salvataggio la pagina si apre con il preset appena scritto
        await expect(page).toHaveURL(/preset_id=/);
        await expect(page.locator('#search')).toHaveValue('E2E');
        await expect(page.locator('#has_tessera')).toHaveValue('yes');
        await expect(page.locator('#status')).toHaveValue('Attivo');

        // La scheda conserva la ricerca
        await page.locator('[data-stato="all"]').click();
        await expect(page.locator('#status')).toHaveValue('all');
        await expect(page.locator('#search')).toHaveValue('E2E');
    });

    test('da telefono: colonne nelle schede e ordine dal menu', async ({ page }) => {
        creaSoci('colonne-tel');
        await page.setViewportSize({ width: 390, height: 780 });
        await loginAdmin(page);
        await page.goto('/soci');

        await scegliColonne(page, 'Applica', ['Data di iscrizione']);
        await expect(page.getByText('Data di iscrizione:').first()).toBeVisible();
        await page.getByLabel('Ordina per').selectOption({ label: 'Data di iscrizione, decrescente' });
        await expect(page).toHaveURL(/ordina=-data_iscrizione/);
        await expect(page.getByLabel('Ordina per')).toHaveValue('-data_iscrizione');
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    });
});

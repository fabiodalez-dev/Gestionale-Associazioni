import { expect, test, type Page } from '@playwright/test';
import { azzeraThrottle, creaSocioConTessera, giornoItaliano, emailUnica, fixture, loginAdmin } from '../helpers';

/** Dalle ore di un volontario iscritto nel registro alla frase per il rendiconto. */

async function percorso(page: Page, prefisso: string): Promise<void> {
    const email = emailUnica(prefisso);
    const socio = creaSocioConTessera(email);
    fixture('marca-volontario', { email });
    const mansione = fixture<{ mansione_id: string; nome: string }>('crea-mansione', { titolo: `Cucina ${prefisso} ${Date.now()}` });
    await loginAdmin(page);

    // Iscrizione nel registro dei volontari
    await page.goto('/registro-volontari');
    await page.locator('#numero_socio').fill(socio.numero_socio);
    await page.locator('#nato_a').fill('Trento');
    await page.locator('#nato_il').fill('1980-05-01');
    await page.locator('#residenza').fill('Via Roma 1, Trento');
    await page.locator('#iniziato_il').fill(giornoItaliano(-1));
    await page.getByRole('button', { name: 'Iscrivi', exact: true }).click();
    await expect(page.getByText('Volontario iscritto.')).toBeVisible();

    // Quattro ore registrate prima di scrivere la tariffa
    await page.goto('/registro-ore');
    await page.locator('#m_socio').selectOption(socio.socio_id);
    await page.locator('#m_ore').fill('4');
    await page.locator('#m_data').fill(giornoItaliano(0));
    await page.locator('#m_mansione').selectOption(mansione.mansione_id);
    await page.getByRole('button', { name: 'Registra ore' }).click();
    await expect(page.getByText('Ore registrate.')).toBeVisible();

    await page.goto('/valore-ore');
    const valore = page.locator('tr', { hasText: mansione.nome }).locator('td').last();
    await expect(valore).toHaveText('0,00 €');
    await expect(page.locator('[data-senza-tariffa]')).toBeVisible();

    await page.getByLabel(mansione.nome).fill('12.50');
    await page.getByRole('button', { name: 'Salva le tariffe' }).click();
    await expect(page.getByText('Tariffe salvate')).toBeVisible();
    // La tariffa nuova non tocca da sola le ore vecchie
    await expect(valore).toHaveText('0,00 €');

    page.once('dialog', (d) => d.accept());
    await page.getByRole('button', { name: 'Usa le tariffe di oggi per queste ore' }).click();
    await expect(page.getByText(/Tariffa assegnata a/)).toBeVisible();
    await expect(valore).toHaveText('50,00 €');
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);

    // La frase si copia dal rendiconto dell'anno
    await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.goto(`/rendiconto-cassa?anno=${giornoItaliano(0).slice(0, 4)}`);
    const frase = page.locator('[data-costi-figurativi]');
    await frase.getByRole('button', { name: 'Copia la frase' }).click();
    await expect(frase.getByRole('button', { name: 'Copiato' })).toBeVisible();
    expect(await page.evaluate(() => navigator.clipboard.readText())).toContain('ore effettivamente prestate');
}

test.describe('Valore delle ore di volontariato', () => {
    test.beforeEach(() => azzeraThrottle());

    test('da computer', async ({ page }) => percorso(page, 'valore-ore'));

    test('da telefono', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 780 });
        await percorso(page, 'valore-ore-tel');
    });
});
